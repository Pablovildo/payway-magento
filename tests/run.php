<?php
/**
 * Pruebas del módulo con el código real de Magento y un Payway simulado que recuerda sus pagos.
 *
 * No necesita una tienda instalada ni toca una base de datos: la tabla y los pedidos viven en memoria.
 *
 * Uso: MAGENTO_PATH=/ruta/a/magento php tests/run.php
 */
declare(strict_types=1);

namespace Csfm\Payway\Model {
    /** Las esperas entre consultas no demoran las pruebas. */
    function sleep(int $seconds): int { return 0; }
}

namespace {

use Csfm\Payway\Model\Attempts;
use Csfm\Payway\Model\Cards;
use Csfm\Payway\Model\CheckoutCard;
use Csfm\Payway\Model\Fee;
use Csfm\Payway\Model\Orders;
use Csfm\Payway\Observer\AssignData;
use Csfm\Payway\Observer\ClearSaleDecision;
use Csfm\Payway\Observer\CopyFee;
use Csfm\Payway\Observer\IsAvailable;
use Csfm\Payway\Observer\PurchaseFailed;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;

if (is_dir((getenv('MAGENTO_PATH') ?: '.') . '/generated/metadata')) {
    exit("Magento está compilado y no acepta las piezas simuladas. Usa una copia sin compilar.\n");
}
require (getenv('MAGENTO_PATH') ?: '.') . '/app/bootstrap.php';
error_reporting(E_ALL);

/** Estado compartido por las piezas simuladas. */
final class World
{
    public static array $config = [];
    public static array $orders = [];
    public static array $attempts = [];
    public static array $locks = [];
    public static array $logs = [];
    public static array $events = [];
    public static string $baseUrl = 'https://tienda.example/';

    /** Payway: pagos por ID, pedidos recibidos y fallas preparadas por operación. */
    public static array $payments = [];
    public static array $requests = [];
    public static array $faults = [];
    public static bool $twoSteps = false;
    public static bool $breakSave = false;
    public static bool $down = false;
}

/** Payway en memoria. Una falla "lost" hace la operación pero pierde la respuesta. */
class FakeCurl extends Curl
{
    private array $answer = [];
    private string $method = '';
    private array $testHeaders = [];
    public function __construct() {}
    public function setTimeout($value) {}
    public function setHeaders($headers) { $this->testHeaders = $headers; }
    public function setOption($name, $value) { if ($name === CURLOPT_CUSTOMREQUEST) { $this->method = $value; } }
    public function getStatus() { return $this->answer[0]; }
    public function getBody() { return json_encode($this->answer[1]); }
    public function get($uri) { $this->handle('GET', $uri, []); }
    public function post($uri, $params) { $this->handle($this->method, $uri, json_decode($params, true)); }

    private function handle(string $method, string $uri, array $body): void
    {
        $path = preg_replace('~^https://[^/]+/api/v2~', '', $uri);
        $operation = $method === 'PUT' ? 'capture' : (str_ends_with($path, '/refunds') ? 'refund' : ($method === 'POST' ? 'pay' : 'query'));
        World::$requests[] = ['operation' => $operation, 'uri' => $uri, 'body' => $body, 'key' => $this->testHeaders['apikey']];
        $fault = isset(World::$faults[$operation]) ? array_shift(World::$faults[$operation]) : null;
        if (World::$down || $fault === 'down') {
            throw new \Exception('Operation timed out');
        }
        if (is_array($fault)) {
            $this->answer = $fault;
            return;
        }
        $this->answer = $this->{$operation}($path, $body);
        if ($fault === 'lost') {
            throw new \Exception('Operation timed out');
        }
    }

    private function pay(string $path, array $body): array
    {
        $id = (string)(9000 + count(World::$payments));
        World::$payments[$id] = [
            'id' => (int)$id, 'site_transaction_id' => $body['site_transaction_id'], 'payment_method_id' => $body['payment_method_id'],
            'amount' => $body['amount'], 'installments' => $body['installments'], 'bin' => $body['bin'],
            'status' => World::$twoSteps ? 'pre_approved' : 'approved',
            'status_details' => ['ticket' => '7297', 'card_authorization_code' => '163524'],
        ];
        return [201, World::$payments[$id]];
    }

    private function capture(string $path, array $body): array
    {
        $payment = &World::$payments[basename($path)];
        if ($payment['status'] !== 'pre_approved') {
            return [400, ['validation_errors' => [['code' => 'invalid_status', 'param' => 'status']]]];
        }
        $payment['status'] = 'approved';
        $payment['amount'] = $body['amount'];
        return [200, $payment];
    }

    private function refund(string $path, array $body): array
    {
        $payment = &World::$payments[explode('/', $path)[2]];
        if (!in_array($payment['status'], ['approved', 'pre_approved'], true)) {
            return [400, ['validation_errors' => [['code' => 'invalid_status', 'param' => 'status']]]];
        }
        // Como la API real: sin importe anula y deja el importe original; con importe, lo resta.
        $payment['amount'] -= $body['amount'] ?? 0;
        if (!isset($body['amount']) || $payment['amount'] === 0) {
            $payment['status'] = $payment['status'] === 'approved' ? 'refunded' : 'annulled';
        }
        return [201, ['id' => 1, 'status' => 'approved']];
    }

    private function query(string $path, array $body): array
    {
        if (preg_match('/siteOperationId=(.+)$/', $path, $match)) {
            $found = array_filter(World::$payments, static fn($p) => $p['site_transaction_id'] === rawurldecode($match[1]));
            return [200, ['results' => array_values($found)]];
        }
        $payment = World::$payments[strtok(basename($path), '?')];
        return [200, $payment + ['card_data' => [
            'card_number' => '450799XXXXXX4905', 'card_holder' => ['name' => 'ANA PEREZ', 'identification' => ['type' => 'dni', 'number' => '30123456']],
        ]]];
    }
}
class FakeCurlFactory extends CurlFactory
{
    public function __construct() {}
    public function create(array $data = []) { return new FakeCurl(); }
}

/** Solo entiende la tabla del módulo; para lo demás responde vacío. */
class MemoryConnection extends \Magento\Framework\DB\Adapter\Pdo\Mysql
{
    public function __construct() {}
    public function __destruct() {}
    public function insert($table, array $bind) { World::$attempts[$bind['reference']] = $bind; return 1; }
    public function delete($table, $where = '') { unset(World::$attempts[$where['reference = ?']]); return 1; }
    public function select()
    {
        return new class extends \Magento\Framework\DB\Select {
            public string $table = '';
            public array $filters = [];
            public function __construct() {}
            public function getConnection() { return new MemoryConnection(); }
            public function __call($name, array $args) { return $this; }
            public function from($name, $cols = '*', $schema = null) { $this->table = is_array($name) ? (string)current($name) : (string)$name; return $this; }
            public function where($cond, $value = null, $type = null) { $this->filters[(string)$cond] = $value; return $this; }
            public function join($name, $cond, $cols = '*', $schema = null) { return $this; }
            public function joinInner($name, $cond, $cols = '*', $schema = null) { return $this; }
            public function joinLeft($name, $cond, $cols = '*', $schema = null) { return $this; }
            public function order($spec) { return $this; }
            public function limit($count = null, $offset = null) { return $this; }
        };
    }
    public function fetchAll($sql, $bind = [], $fetchMode = null)
    {
        if (!is_object($sql) || ($sql->table ?? '') !== 'csfm_payway_attempt') {
            return [];
        }
        return array_values(array_filter(World::$attempts, static fn($row) =>
            (!isset($sql->filters['quote_id = ?']) || $row['quote_id'] === $sql->filters['quote_id = ?'])
            && (!isset($sql->filters['created < ?']) || $row['created'] < $sql->filters['created < ?'])));
    }
    public function fetchRow($sql, $bind = [], $fetchMode = null) { return []; }
    public function fetchPairs($sql, $bind = []) { return []; }
    public function fetchCol($sql, $bind = []) { return []; }
    public function fetchOne($sql, $bind = []) { return false; }
    public function describeTable($tableName, $schemaName = null) { return []; }
    public function quoteInto($text, $value, $type = null, $count = null) { return $text; }
    public function quoteIdentifier($ident, $auto = false) { return (string)(is_array($ident) ? end($ident) : $ident); }
    public function prepareSqlCondition($fieldName, $condition) { return ''; }
}
class MemoryDatabase extends \Magento\Framework\App\ResourceConnection
{
    public function __construct() {}
    public function getConnection($resourceName = self::DEFAULT_CONNECTION) { return new MemoryConnection(); }
    public function getConnectionByName($connectionName) { return new MemoryConnection(); }
    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION) { return (string)(is_array($modelEntity) ? $modelEntity[0] : $modelEntity); }
}

class MemoryOrders extends \Magento\Sales\Model\ResourceModel\Order
{
    public function __construct() {}
    public function getConnection() { return new class { public function getTransactionLevel() { return 0; } }; }
    public function getIdFieldName() { return 'entity_id'; }
    public function save(\Magento\Framework\Model\AbstractModel $order)
    {
        if (World::$breakSave) {
            throw new \RuntimeException('base de datos caída');
        }
        $order->store();
        return $this;
    }
    public function load(\Magento\Framework\Model\AbstractModel $order, $value, $field = null)
    {
        foreach (World::$orders as $saved) {
            if ((string)$saved->getData($field ?: 'entity_id') === (string)$value) {
                $order->copyFrom($saved);
            }
        }
        return $this;
    }
}

class MemoryLocks implements LockManagerInterface
{
    public function lock(string $name, int $timeout = -1): bool { return isset(World::$locks[$name]) ? false : World::$locks[$name] = true; }
    public function unlock(string $name): bool { unset(World::$locks[$name]); return true; }
    public function isLocked(string $name): bool { return isset(World::$locks[$name]); }
}

/** Ajustes de la prueba y, si no están, los de config.xml. */
class MemoryConfig implements ScopeConfigInterface
{
    private static ?\SimpleXMLElement $defaults = null;
    public function getValue($path, $scopeType = 'default', $scopeCode = null)
    {
        if (!str_starts_with((string)$path, 'payment/csfm_payway/')) {
            return null;
        }
        $field = substr($path, 20);
        self::$defaults ??= simplexml_load_file(__DIR__ . '/../src/etc/config.xml');
        $default = self::$defaults->default->payment->csfm_payway->{$field};
        return World::$config[$field] ?? (isset($default[0]) ? (string)$default : null);
    }
    public function isSetFlag($path, $scopeType = 'default', $scopeCode = null) { return (bool)$this->getValue($path); }
}

/** Totales de la factura sin envío, descuentos ni impuestos, que piden una base de datos. */
class InvoiceTotals extends Order\Invoice\Config
{
    public function __construct() {}
    public function getTotalModels()
    {
        return array_map(static fn($class) => $GLOBALS['om']->create($class), [
            Order\Invoice\Total\Subtotal::class, Order\Invoice\Total\Grand::class, \Csfm\Payway\Model\Total\Invoice::class,
        ]);
    }
}

/** Varios complementos de Magento piden la sesión del cliente; aquí no hay ninguna. */
class NoSession extends \Magento\Customer\Model\Session
{
    public function __construct() {}
}
class NoCheckoutSession extends \Magento\Checkout\Model\Session
{
    public function __construct() {}
}
class NoLoginAsCustomer implements \Magento\LoginAsCustomerApi\Api\GetLoggedAsCustomerAdminIdInterface
{
    public function execute(): int { return 0; }
}

class PlainEncryptor implements \Magento\Framework\Encryption\EncryptorInterface
{
    public function getHash($password, $salt = false) { return ''; }
    public function hash($data) { return ''; }
    public function validateHash($password, $hash) { return true; }
    public function isValidHash($password, $hash) { return true; }
    public function validateHashVersion($hash, $validateCount = false) { return true; }
    public function encrypt($data) { return '0:3:' . strrev(base64_encode($data)); }
    public function decrypt($data) { return base64_decode(strrev(substr($data, 4))); }
    public function validateKey($key) { return true; }
}

class MemoryLogger extends \Psr\Log\AbstractLogger
{
    public function log($level, $message, array $context = []): void { World::$logs[] = "$level $message"; }
}

class TestStore extends DataObject
{
    public function isActive() { return true; }
    public function getConfig($path) { return null; }
    public function getBaseUrl($type = null, $secure = null) { return World::$baseUrl; }
    public function getBaseCurrency() { return new TestCurrency(); }
}
class TestCurrency extends DataObject
{
    public function formatTxt($price, $options = []) { return '$ ' . number_format((float)$price, 2, ',', '.'); }
}
class OneStore implements \Magento\Store\Model\StoreManagerInterface
{
    public function setIsSingleStoreModeAllowed($value) {}
    public function hasSingleStore() { return true; }
    public function isSingleStoreMode() { return true; }
    public function getStore($storeId = null) { return new TestStore(['id' => 1, 'store_id' => 1]); }
    public function getStores($withDefault = false, $codeKey = false) { return [$this->getStore()]; }
    public function getWebsite($websiteId = null) { return new DataObject(['id' => 1]); }
    public function getWebsites($withDefault = false, $codeKey = false) { return []; }
    public function reinitStores() {}
    public function getDefaultStoreView() { return $this->getStore(); }
    public function getGroup($groupId = null) { return null; }
    public function getGroups($withDefault = false) { return []; }
    public function setCurrentStore($store) {}
}

/** Ejecuta los observadores del módulo que las pruebas llaman a mano y anota los demás eventos. */
class RecordedEvents implements \Magento\Framework\Event\ManagerInterface
{
    public function dispatch($eventName, array $data = [])
    {
        World::$events[] = [$eventName, $data];
    }
}

class TestAddress extends \Magento\Quote\Model\Quote\Address
{
    public function __construct() {}
}
class TestQuote extends \Magento\Quote\Model\Quote
{
    public ?object $testPayment = null;
    public object $testAddress;
    public float $net = 0;
    public function __construct() {}
    public function getId() { return $this->getData('entity_id'); }
    public function getStoreId() { return 1; }
    public function isVirtual() { return false; }
    public function getPayment() { return $this->testPayment; }
    public function getShippingAddress() { return $this->testAddress; }
    /** Total del carrito: lo suma solo el módulo, después de los demás. */
    public function collectTotals()
    {
        global $om;
        $total = new \Magento\Quote\Model\Quote\Address\Total([], new \Magento\Framework\Serialize\Serializer\Json());
        $total->setData(['grand_total' => $this->net, 'base_grand_total' => $this->net]);
        $assignment = $om->create(\Magento\Quote\Api\Data\ShippingAssignmentInterface::class);
        $assignment->setItems([1]);
        $assignment->setShipping($om->create(\Magento\Quote\Api\Data\ShippingInterface::class)->setAddress($this->testAddress));
        $om->get(\Csfm\Payway\Model\Total\Quote::class)->collect($this, $assignment, $total);
        $this->testAddress->addData($total->getData());
        return $this;
    }
}
class TestQuotePayment extends \Magento\Quote\Model\Quote\Payment
{
    public ?object $testQuote = null;
    public function __construct() {}
    public function getQuote() { return $this->testQuote; }
}

class TestItem extends Order\Item
{
    public function getProduct() { return null; }
    public function getChildrenItems() { return []; }
}

class TestOrder extends Order
{
    public array $testInvoices = [];
    public array $testMemos = [];
    public function copyFrom(TestOrder $saved): void
    {
        $this->setData($saved->getData());
        $this->setPayment(clone $saved->getPayment());
        $copy = fn(array $objects) => array_map(fn($object) => (clone $object)->setOrder($this), $objects);
        $this->setData('test_items', $copy($saved->getAllItems()));
        $this->testInvoices = $copy($saved->testInvoices);
        $this->testMemos = $copy($saved->testMemos);
        foreach ($this->testInvoices as $invoice) {
            $invoice->setItems(array_map(
                fn($item) => (clone $item)->setInvoice($invoice)->setOrderItem($this->getItemById($item->getOrderItemId())),
                [...$invoice->getItems()]
            ));
        }
    }
    /** Al guardar, el pedido y sus facturas reciben un número. */
    public function store(): void
    {
        foreach ($this->testInvoices as $position => $invoice) {
            $invoice->setId($invoice->getId() ?: 700 + $position);
        }
        World::$orders[$this->getId()] = $this;
        $GLOBALS['om']->get(\Csfm\Payway\Observer\ReturnCoupon::class)->execute(new Observer(['order' => $this]));
    }
    public function getAllItems() { return $this->getData('test_items'); }
    public function getItems() { return $this->getData('test_items'); }
    public function getAllVisibleItems() { return $this->getData('test_items'); }
    public function getItemById($itemId) { return $this->getData('test_items')[$itemId]; }
    public function getStore() { return new TestStore(['id' => 1, 'store_id' => 1]); }
    public function getBaseCurrency() { return new TestCurrency(); }
    public function getOrderCurrency() { return new TestCurrency(); }
    public function getAddresses() { return []; }
    public function getInvoiceCollection() { return new TestCollection($this->testInvoices, $this); }
    public function hasInvoices() { return count($this->testInvoices); }
    public function getCreditmemosCollection() { return new TestCollection($this->testMemos); }
    public function addRelatedObject(\Magento\Framework\Model\AbstractModel $object)
    {
        if ($object instanceof Order\Invoice && !in_array($object, $this->testInvoices, true)) {
            $this->testInvoices[] = $object;
        }
        return $this;
    }
}
class TestCollection extends ArrayIterator
{
    public function __construct(array $items, private ?TestOrder $order = null) { parent::__construct($items); }
    public function addItem($invoice) { $this->order->addRelatedObject($invoice); return $this; }
    public function getSize() { return count($this); }
    public function getItems() { return $this->getArrayCopy(); }
}
class TestOrderFactory extends OrderFactory
{
    public function __construct() {}
    public function create(array $data = []) { return $GLOBALS['om']->create(TestOrder::class); }
}

class RecordedCoupons extends \Magento\SalesRule\Model\Coupon\UpdateCouponUsages
{
    public static array $returned = [];
    public function __construct() {}
    public function execute(\Magento\Sales\Api\Data\OrderInterface $subject, bool $increment): \Magento\Sales\Api\Data\OrderInterface
    {
        self::$returned[] = [(int)$subject->getId(), $increment];
        return $subject;
    }
}

class RecordedEmails extends Order\Email\Sender\InvoiceSender
{
    public static array $sent = [];
    public function __construct() {}
    public function send(Order\Invoice $invoice, $forceSyncMode = false) { self::$sent[] = (float)$invoice->getGrandTotal(); return true; }
}

/** Bloque del pago sin plantilla. */
class TestInfo extends \Csfm\Payway\Block\Info
{
    public function __construct()
    {
        global $om;
        $this->_appState = $om->get(\Magento\Framework\App\State::class);
        $this->_storeManager = $om->get(\Magento\Store\Model\StoreManagerInterface::class);
        (new ReflectionProperty(\Csfm\Payway\Block\Info::class, 'payments'))->setValue($this, $om->get(\Csfm\Payway\Model\Payments::class));
    }
    public function formatDate($date = null, $format = 3, $showTime = false, $timezone = null) { return $date; }
}

/** Pedidos en "Payment Review", sin base de datos. */
class PendingFactory extends \Magento\Sales\Model\ResourceModel\Order\CollectionFactory
{
    public function __construct() {}
    public function create($customerId = null)
    {
        return new class {
            private array $filters = [];
            public function addFieldToFilter($field, $condition) { $this->filters[$field] = $condition; return $this; }
            public function setOrder($field, $direction) { return $this; }
            public function setPageSize($size) { return $this; }
            public function getTable($name) { return $name; }
            public function getSelect() { return (new MemoryConnection())->select(); }
            public function load() { return $this; }
            public function getColumnValues($name)
            {
                return array_keys(array_filter(World::$orders, static fn($order) => $order->getState() === Order::STATE_PAYMENT_REVIEW));
            }
            public function getFirstItem()
            {
                foreach (World::$orders as $order) {
                    if ($order->getIncrementId() === $this->filters['increment_id']) {
                        return $order;
                    }
                }
                return new DataObject();
            }
        };
    }
}
/** Guarda el pedido y sus facturas en memoria. */
class MemoryTransactions extends \Magento\Framework\DB\TransactionFactory
{
    public function __construct() {}
    public function create(array $data = [])
    {
        return new class {
            private array $objects = [];
            public function addObject($object) { $this->objects[] = $object; return $this; }
            public function save()
            {
                foreach ($this->objects as $object) {
                    if ($object instanceof Order\Invoice) {
                        $object->getOrder()->addRelatedObject($object);
                    } else {
                        $object->store();
                    }
                }
            }
        };
    }
}
/** Transacciones de pago, en memoria. */
class MemoryTransactionsRepository extends Order\Payment\Transaction\Repository
{
    public static array $saved = [];
    public function __construct() {}
    public function create() { return $GLOBALS['om']->create(TestTransaction::class); }
    public function getByTransactionId($transactionId, $paymentId, $orderId) 
    {
        foreach (self::$saved as $transaction) {
            if ($transaction->getTxnId() === $transactionId && $transaction->getOrderId() == $orderId) {
                return $transaction;
            }
        }
        return false;
    }
    public function getByTransactionType($transactionType, $paymentId)
    {
        foreach (array_reverse(self::$saved) as $transaction) {
            if ($transaction->getTxnType() === $transactionType && $transaction->getPaymentId() == $paymentId) {
                return $transaction;
            }
        }
        return false;
    }
}
class TestTransaction extends Order\Payment\Transaction
{
    public function setTxnId($txnId)
    {
        MemoryTransactionsRepository::$saved[spl_object_id($this)] = $this;
        return parent::setTxnId($txnId);
    }
    public function getChildTransactions($types = null, $txnId = null, $recursive = true) { return []; }
    public function getParentTransaction($shouldLoad = true) { return false; }
    public function hasChildTransaction($types = null, $txnId = null) { return false; }
    public function close($shouldSave = true) { $this->setIsClosed(1); return $this; }
}

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->configure(['preferences' => [
    ScopeConfigInterface::class => MemoryConfig::class,
    \Magento\Framework\App\ResourceConnection::class => MemoryDatabase::class,
    \Magento\Sales\Model\ResourceModel\Order::class => MemoryOrders::class,
    OrderFactory::class => TestOrderFactory::class,
    \Magento\Sales\Model\ResourceModel\Order\CollectionFactory::class => PendingFactory::class,
    \Magento\Framework\DB\TransactionFactory::class => MemoryTransactions::class,
    \Magento\Sales\Api\TransactionRepositoryInterface::class => MemoryTransactionsRepository::class,
    CurlFactory::class => FakeCurlFactory::class,
    Order\Invoice\Config::class => InvoiceTotals::class,
    \Magento\Customer\Model\Session::class => NoSession::class,
    \Magento\Checkout\Model\Session::class => NoCheckoutSession::class,
    \Magento\LoginAsCustomerApi\Api\GetLoggedAsCustomerAdminIdInterface::class => NoLoginAsCustomer::class,
    LockManagerInterface::class => MemoryLocks::class,
    \Magento\SalesRule\Model\Coupon\UpdateCouponUsages::class => RecordedCoupons::class,
    Order\Email\Sender\InvoiceSender::class => RecordedEmails::class,
    \Magento\Framework\Encryption\EncryptorInterface::class => PlainEncryptor::class,
    \Magento\Store\Model\StoreManagerInterface::class => OneStore::class,
    \Magento\Framework\Event\ManagerInterface::class => RecordedEvents::class,
], \Csfm\Payway\Model\Log::class => ['arguments' => ['logger' => ['instance' => MemoryLogger::class]]]]);
$om->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');

$failures = 0;
$checks = 0;
function check(string $name, $actual, $expected): void
{
    global $failures, $checks;
    $checks++;
    $ok = $actual === $expected;
    $failures += $ok ? 0 : 1;
    echo $ok ? '  ok    ' : '  FALLA ', $name, "\n";
    if (!$ok) {
        echo '        obtenido: ', json_encode($actual, JSON_UNESCAPED_UNICODE), "\n        esperado: ", json_encode($expected, JSON_UNESCAPED_UNICODE), "\n";
    }
}

const FORM = [
    'card' => '1', 'plan' => '1', 'token' => 'ae9fc3e5-ff41-4de2-9c91-81030be1c4a6', 'bin' => '450799', 'last_four_digits' => '4905',
    'cc_exp_month' => '08', 'cc_exp_year' => '30', 'card_holder_name' => 'ANA PEREZ', 'card_holder_doc_number' => '30123456',
];

function reset_world(array $config = []): void
{
    foreach (['orders', 'attempts', 'locks', 'logs', 'events', 'payments', 'requests', 'faults'] as $name) {
        World::${$name} = [];
    }
    MemoryTransactionsRepository::$saved = [];
    World::$twoSteps = World::$down = false;
    World::$baseUrl = 'https://tienda.example/';
    World::$config = $config + [
        'active' => '1', 'public_key_test' => 'publica', 'private_key_test' => '0:3:' . strrev(base64_encode('privada')),
        'cards' => '{"a":{"card":"1","plans":"1, 3=13, 6:1.15"},"b":{"card":"31","plans":"1"}}',
    ];
}

/** Carrito con el formulario ya enviado. */
function cart(array $form = FORM, float $net = 12100.0): TestQuote
{
    global $om;
    static $id = 5000;
    $quote = new TestQuote();
    $payment = new TestQuotePayment();
    $quote->setData(['entity_id' => ++$id, 'base_currency_code' => 'ARS', 'quote_currency_code' => 'ARS']);
    $quote->net = $net;
    $quote->testPayment = $payment;
    $quote->testAddress = new TestAddress();
    $payment->testQuote = $quote;
    $payment->setMethod('csfm_payway');
    fill($quote, $form);
    return $quote;
}
function fill(TestQuote $quote, array $form): void
{
    global $om;
    $om->get(AssignData::class)->execute(new Observer([
        'payment_model' => $quote->testPayment, 'data' => new DataObject(['additional_data' => $form]),
    ]));
}

/** Convierte el carrito en pedido y lo cobra con el flujo real de Magento. */
function buy(TestQuote $quote, bool $isSaved = true): TestOrder
{
    global $om;
    static $id = 100;
    $id++;
    $order = $om->create(TestOrder::class);
    $payment = $om->create(Order\Payment::class);
    $payment->setData(['entity_id' => $id, 'method' => 'csfm_payway', 'additional_information' => $quote->testPayment->getAdditionalInformation()]);
    $item = $om->create(TestItem::class);
    $item->setData([
        'item_id' => 1, 'sku' => 'REMERA-M', 'name' => 'Remera', 'product_type' => 'simple', 'qty_ordered' => 2, 'price' => 6050.0, 'base_price' => 6050.0,
        'row_total' => 12100.0, 'base_row_total' => 12100.0, 'qty_invoiced' => 0, 'qty_refunded' => 0, 'qty_canceled' => 0, 'qty_shipped' => 0,
    ])->setOrder($order);
    $order->setData([
        'entity_id' => $isSaved ? $id : null, 'increment_id' => '000000' . $id, 'store_id' => 1, 'quote_id' => $quote->getId(),
        'customer_email' => 'ana@example.com', 'customer_id' => 7, 'remote_ip' => '181.30.1.2', 'is_virtual' => 1,
        'base_currency_code' => 'ARS', 'order_currency_code' => 'ARS', 'created_at' => gmdate('Y-m-d H:i:s'),
        'subtotal' => 12100.0, 'base_subtotal' => 12100.0, 'grand_total' => $quote->testAddress->getGrandTotal(),
        'base_grand_total' => $quote->testAddress->getBaseGrandTotal(), 'base_to_order_rate' => 1, 'status_histories' => [], 'test_items' => [1 => $item],
    ]);
    $order->setPayment($payment);
    $om->get(CopyFee::class)->execute(new Observer(['order' => $order, 'quote' => $quote]));
    $order->place();
    if ($isSaved) {
        $order->store();
    }
    return $order;
}
function failure(callable $action): string
{
    try {
        $action();
    } catch (\Magento\Framework\Exception\LocalizedException $e) {
        return $e->getMessage();
    }
    return '';
}
function info(TestOrder $order, string $key) { return $order->getPayment()->getAdditionalInformation($key); }
function fresh(TestOrder $order): TestOrder { return World::$orders[$order->getId()]; }
function operations(): array { return array_column(World::$requests, 'operation'); }
function notes(TestOrder $order): string { return implode(' # ', array_map(static fn($h) => $h->getComment(), $order->getStatusHistories())); }
function charged(): int
{
    return array_sum(array_map(static fn($p) => in_array($p['status'], ['approved', 'pre_approved'], true) ? $p['amount'] : 0, World::$payments));
}
function refund(TestOrder $order, float $subtotal, bool $isLast): Order\Creditmemo
{
    global $om;
    $memo = $om->create(TestMemo::class);
    $memo->testLast = $isLast;
    $memo->setOrder($order);
    $memo->setData(['base_subtotal' => $subtotal, 'grand_total' => $subtotal, 'base_grand_total' => $subtotal, 'do_transaction' => true] + $memo->getData());
    $om->get(\Csfm\Payway\Model\Total\Creditmemo::class)->collect($memo);
    $memo->setInvoice($order->testInvoices[0]);
    $order->getPayment()->refund($memo);
    $memo->setId(800 + count($order->testMemos));
    $order->testMemos[] = $memo;
    return $memo;
}
class TestMemo extends Order\Creditmemo
{
    public bool $testLast = false;
    public function isLast() { return $this->testLast; }
}

echo "Compra en un paso\n";
reset_world();
$order = buy(cart());
$sent = World::$requests[0];
check('pedido pagado y facturado', [$order->getState(), count($order->testInvoices), (float)$order->getBaseTotalPaid()], ['processing', 1, 12100.0]);
check('ambiente y clave privada', [$sent['uri'], $sent['key']], ['https://developers.decidir.com/api/v2/payments', 'privada']);
check('datos del cobro', array_diff_key($sent['body'], ['site_transaction_id' => 1]), [
    'token' => FORM['token'], 'payment_method_id' => 1, 'bin' => '450799', 'amount' => 1210000, 'currency' => 'ARS', 'installments' => 1,
    'payment_type' => 'single', 'sub_payments' => [], 'description' => 'Pedido ' . $order->getIncrementId(),
    'customer' => ['id' => '7', 'email' => 'ana@example.com', 'ip_address' => '181.30.1.2'],
]);
check('referencia única con el número de pedido', (bool)preg_match('/^' . $order->getIncrementId() . '-[0-9a-f]{8}$/', $sent['body']['site_transaction_id']), true);
$saved = $order->getPayment()->getAdditionalInformation();
unset($saved['reference'], $saved['authorized_at']);
check('datos guardados', $saved, [
    'card' => 1, 'plan' => 1, 'mode' => 'test', 'cents' => 1210000, 'payment_method_id' => 1, 'card_name' => 'Visa Crédito', 'installments' => 1,
    'bin' => '450799', 'last_four_digits' => '4905', 'cc_exp_month' => '08', 'cc_exp_year' => '30', 'state' => 'captured', 'payment_id' => '9000',
    'ticket' => '7297', 'authorization' => '163524', 'refunded_cents' => 0,
]);
check('sin token, titular ni documento en el pedido ni en el registro', (bool)preg_match('/ae9fc3e5|ANA|30123456/', json_encode($order->getPayment()->getData()) . implode(World::$logs)), false);
$verified = array_values(array_filter(World::$events, static fn($e) => $e[0] === 'csfm_payway_card_verified'));
check('avisa titular y documento confirmados por Payway', $verified[0][1]['card'], ['card_holder_name' => 'ANA PEREZ', 'card_holder_doc_number' => '30123456']);
check('número de transacción', $order->getPayment()->getLastTransId(), '9000');

echo "Cuotas y recargo\n";
reset_world();
$quote = cart(['plan' => '6'] + FORM);
check('recargo en el carrito', [$quote->testAddress->getGrandTotal(), $quote->testAddress->getData(Fee::FIELD)], [13915.0, 1815.0]);
fill($quote, []);
check('elegir el medio sin datos conserva el plan', $quote->testAddress->getGrandTotal(), 13915.0);
$order = buy($quote);
check('se cobra con recargo', [World::$requests[0]['body']['amount'], World::$requests[0]['body']['installments']], [1391500, 6]);
check('la factura incluye el recargo', [(float)$order->testInvoices[0]->getGrandTotal(), $order->testInvoices[0]->getData(Fee::FIELD)], [13915.0, 1815.0]);
fill($quote, ['plan' => '1'] + FORM);
check('cambiar de plan quita el recargo', [$quote->testAddress->getGrandTotal(), $quote->testAddress->getData(Fee::FIELD)], [12100.0, 0.0]);
$quote->testPayment->setMethod('checkmo');
$quote->testPayment->setAdditionalInformation('plan', 6);
$quote->collectTotals();
check('otro medio de pago no tiene recargo', $quote->testAddress->getGrandTotal(), 12100.0);
$memo = refund($order, 6050.0, false);
check('devolución parcial: parte del recargo', [$memo->getData(Fee::FIELD), end(World::$requests)['body']], [907.5, ['amount' => 695750]]);
$memo = refund($order, 6050.0, true);
check('devolución final: el resto exacto', [$memo->getData(Fee::FIELD), end(World::$requests)['body'], charged()], [907.5, ['amount' => 695750], 0]);
check('no se devuelve de más', failure(fn() => refund($order, 100.0, false)), 'El importe a devolver no es válido.');
reset_world();
$order = buy(cart(['plan' => '13'] + FORM));
check('código de plan: Payway recibe 13 y el pedido guarda 3 cuotas', [World::$requests[0]['body']['installments'], info($order, 'installments')], [13, 3]);
$quote = cart(['plan' => '6'] + FORM);
$quote->testAddress->setData(Fee::BASE_FIELD, 1.0);
check('total manipulado: no cobra', [failure(fn() => buy($quote)), count(World::$payments)], ['El total cambió. Recarga la página y revisa las cuotas.', 1]);
check('plan no ofrecido: no cobra', failure(fn() => buy(cart(['plan' => '12'] + FORM))), 'Faltan datos de la tarjeta. Complétalos y vuelve a intentar.');
check('token con formato inválido: no cobra', failure(fn() => buy(cart(['token' => '<script>'] + FORM))), 'Faltan datos de la tarjeta. Complétalos y vuelve a intentar.');
$cards = $om->get(Cards::class);
check('planes válidos', [array_keys($cards->parse(1, '1,3,6')), $cards->parse(1, '6:1,15')[6]['rate'], $cards->parse(31, '1') !== null], [[1, 3, 6], 1.15, true]);
check('planes inválidos', [$cards->parse(1, '3, 3'), $cards->parse(1, '6:0.9'), $cards->parse(31, '3'), $cards->parse(1, 'abc'), $cards->parse(999, '1')], [null, null, null, null, null]);

echo "Rechazos y errores\n";
reset_world();
World::$faults['pay'] = [[402, ['id' => 1, 'status' => 'rejected', 'status_details' => ['error' => ['type' => 'insufficient_amount', 'reason' => ['id' => 51, 'description' => 'FONDOS INSUFICIENTES']]]]]];
check('rechazo del banco', [failure(fn() => buy(cart())), World::$attempts], ['La tarjeta no tiene fondos suficientes. Usa otra.', []]);
World::$faults['pay'] = [[400, ['error_type' => 'invalid_request_error', 'validation_errors' => [['code' => 'invalid_param', 'param' => 'bin']]]]];
check('tarjeta equivocada', failure(fn() => buy(cart())), 'El número no corresponde a la tarjeta elegida. Revisa si es de crédito o de débito.');
World::$faults['pay'] = [[401, ['message' => 'Invalid authentication credentials']]];
check('clave incorrecta: no dice el motivo al cliente', failure(fn() => buy(cart())), 'No pudimos procesar el pago. No se cobró. Vuelve a intentar o usa otro medio de pago.');
$quote = cart();
World::$faults['pay'] = [[402, ['id' => 1, 'status' => 'rejected']]];
failure(fn() => buy($quote));
check('el token no se reutiliza', failure(fn() => buy($quote)), 'Faltan datos de la tarjeta. Complétalos y vuelve a intentar.');
fill($quote, FORM);
check('nuevo intento del mismo carrito', buy($quote)->getState(), 'processing');

echo "Respuestas perdidas\n";
reset_world();
World::$faults['pay'] = ['lost'];
$order = buy(cart());
check('el pago existía: se encuentra y no se repite', [$order->getState(), array_count_values(operations())['pay'], charged()], ['processing', 1, 1210000]);
reset_world();
World::$faults = ['pay' => ['lost'], 'query' => ['down', 'down']];
$order = buy(cart());
check('Payway no responde: pedido en revisión y sin pagar', [$order->getState(), info($order, 'state'), (float)$order->getBaseTotalPaid()], ['payment_review', 'pending', 0.0]);
World::$down = true;
$om->get(Orders::class)->confirmPending();
check('sigue sin responder: no cambia nada', fresh($order)->getState(), 'payment_review');
World::$down = false;
$om->get(Orders::class)->confirmPending();
$order = fresh($order);
check('se confirma solo', [$order->getState(), info($order, 'state'), (float)$order->getBaseTotalPaid(), charged()], ['processing', 'captured', 12100.0, 1210000]);
refund($order, 12100.0, true);
check('y se puede devolver', charged(), 0);
reset_world();
World::$faults['pay'] = ['down'];
$order = buy(cart());
$om->get(Orders::class)->confirmPending();
check('el pago no aparece todavía: espera', fresh($order)->getState(), 'payment_review');
fresh($order)->setCreatedAt(gmdate('Y-m-d H:i:s', time() - 1300));
$om->get(Orders::class)->confirmPending();
check('no existe después de 20 minutos: se cancela', [fresh($order)->getState(), str_contains(notes(fresh($order)), 'no se cobró')], ['canceled', true]);
check('y se devuelve el uso del cupón', end(RecordedCoupons::$returned), [(int)$order->getId(), false]);
reset_world(['payment_action' => 'authorize']);
World::$twoSteps = true;
World::$faults = ['pay' => ['lost'], 'query' => ['down', 'down']];
$order = buy(cart());
fresh($order)->setCreatedAt(gmdate('Y-m-d H:i:s', time() - 2 * 86400));
World::$events = [];
$om->get(Orders::class)->confirmPending();
$limit = $om->get(\Csfm\Payway\Model\Payments::class)->captureLimit(fresh($order)->getPayment());
check('confirmado tarde: el plazo corre desde la compra', (int)round(($limit - time()) / 86400), 13);
check('avisa la confirmación con el pedido guardado', array_map(static fn($e) => $e[1]['order']->getState(), array_values(array_filter(World::$events, static fn($e) => $e[0] === Orders::EVENT_CONFIRMED))), ['processing']);
reset_world();
World::$faults = ['pay' => ['lost'], 'query' => ['down', 'down', 'down', 'down', 'down']];
$order = buy(cart());
fresh($order)->setCreatedAt(gmdate('Y-m-d H:i:s', time() - 3 * 86400 - 60));
$om->get(Orders::class)->confirmPending();
$om->get(Orders::class)->confirmPending();
check('tres días sin respuesta: avisa una vez y deja de consultar', [fresh($order)->getState(), substr_count(notes(fresh($order)), 'Get Payment Update'), count(World::$faults['query'])], ['payment_review', 1, 2]);

reset_world();
World::$twoSteps = true;
World::$faults = ['pay' => ['lost'], 'query' => ['down', 'down'], 'capture' => ['down', [402, ['id' => 1, 'status' => 'rejected']]]];
$order = buy(cart());
$om->get(Orders::class)->confirmPending();
check('autorizado tarde y sin respuesta al cobrar: sigue en revisión', [fresh($order)->getState(), World::$payments['9000']['status']], ['payment_review', 'pre_approved']);
World::$faults['refund'] = ['down'];
$om->get(Orders::class)->confirmPending();
check('Payway no lo quiere cobrar ni responde al anular: se repite', [fresh($order)->getState(), info(fresh($order), 'state')], ['payment_review', 'pending']);
World::$faults['capture'] = [[402, ['id' => 1, 'status' => 'rejected']]];
$om->get(Orders::class)->confirmPending();
check('después lo anula y cancela el pedido', [fresh($order)->getState(), World::$payments['9000']['status'], str_contains(notes(fresh($order)), 'no se cobró')], ['canceled', 'annulled', true]);
reset_world(['payment_action' => 'authorize']);
World::$faults = ['pay' => ['lost'], 'query' => ['down', 'down']];
$order = buy(cart());
$om->get(Orders::class)->confirmPending();
check('cobrado en un paso y confirmado tarde: también avisa', [info(fresh($order), 'state'), str_contains(notes(fresh($order)), 'no vuelve a cobrar')], ['captured', true]);

echo "Compras que no terminan\n";
reset_world();
$quote = cart();
$order = buy($quote, false);
check('cobrado pero sin pedido guardado', [charged(), count(World::$attempts)], [1210000, 1]);
$om->get(PurchaseFailed::class)->execute(new Observer(['quote' => $quote, 'order' => $order]));
check('se devuelve enseguida', [charged(), World::$attempts], [0, []]);
buy($quote = cart(), false);
World::$down = true;
$om->get(PurchaseFailed::class)->execute(new Observer(['quote' => $quote]));
World::$down = false;
check('Payway caído: queda anotado', [charged(), count(World::$attempts)], [1210000, 1]);
fill($quote, FORM);
check('el cliente reintenta: devuelve el anterior y cobra una sola vez', [buy($quote)->getState(), charged()], ['processing', 1210000]);
reset_world();
buy($quote = cart(), false);
World::$down = true;
fill($quote, FORM);
check('no se sabe qué pasó: no cobra de nuevo', failure(fn() => buy($quote)), 'Todavía estamos confirmando tu pago anterior. Espera unos minutos antes de volver a intentar.');
World::$down = false;
$om->get(Attempts::class)->review();
check('la tarea espera a que la compra termine', charged(), 1210000);
foreach (World::$attempts as &$row) { $row['created'] -= 700; }
unset($row);
$om->get(Attempts::class)->review();
check('después devuelve el cobro sin pedido', [charged(), World::$attempts], [0, []]);
$order = buy(cart());
foreach (World::$attempts as &$row) { $row['created'] -= 700; }
unset($row);
$om->get(Attempts::class)->review();
check('un pedido guardado no se devuelve', [charged(), World::$attempts], [1210000, []]);

echo "Autorizar y cobrar después\n";
reset_world(['payment_action' => 'authorize']);
World::$twoSteps = true;
$order = buy(cart(['plan' => '6'] + FORM));
check('autorizado sin factura', [$order->getState(), count($order->testInvoices), info($order, 'state'), World::$payments['9000']['status']], ['processing', 0, 'authorized', 'pre_approved']);
$decide = static function (TestOrder $order, bool $isApproved): void {
    global $om;
    $om->get(ClearSaleDecision::class)->execute(new Observer(['order' => fresh($order), 'is_approved' => $isApproved]));
};
$decide($order, true);
$order = fresh($order);
check('ClearSale aprueba: se cobra con recargo', [info($order, 'state'), World::$payments['9000']['status'], count($order->testInvoices), (float)$order->getBaseTotalPaid()], ['captured', 'approved', 1, 13915.0]);
$decide($order, false);
check('y se envía el correo de la factura', RecordedEmails::$sent, [13915.0]);
$busy = buy(cart());
World::$locks = ['csfm_payway_' . $busy->getId() => true];
$error = '';
try {
    $decide($busy, true);
} catch (\RuntimeException $e) {
    $error = $e->getMessage();
}
World::$locks = [];
$broken = buy(cart());
World::$breakSave = true;
$failed = false;
try {
    $decide($broken, false);
} catch (\RuntimeException $e) {
    $failed = true;
}
World::$breakSave = false;
check('la base falla al anular: lo informa para que se repita', [$failed, info(fresh($broken), 'state')], [true, 'authorized']);
$decide($broken, false);
check('y al repetir termina', [info(fresh($broken), 'state'), fresh($broken)->getState()], ['voided', 'canceled']);
unset(World::$payments[(string)info($broken, 'payment_id')]);
check('pedido en uso: lo informa para que se repita', [$error, info(fresh($busy), 'state')], ['Payway: la decisión no se pudo aplicar.', 'authorized']);
unset(World::$payments[(string)info($busy, 'payment_id')]);
check('un rechazo posterior no devuelve lo cobrado', [charged(), fresh($order)->getState()], [1391500, 'processing']);

$order = buy(cart());
$order->setHoldBeforeState('processing')->setHoldBeforeStatus('processing')->setState('holded')->setStatus('csfm_rejected');
RecordedCoupons::$returned = [];
$decide($order, false);
check('ClearSale rechaza: devuelve el uso del cupón', RecordedCoupons::$returned, [[(int)$order->getId(), false]]);
check('ClearSale rechaza: se anula y se cancela', [fresh($order)->getState(), info(fresh($order), 'state'), World::$payments['9001']['status']], ['canceled', 'voided', 'annulled']);

$order = buy(cart());
World::$faults['capture'] = [[400, ['validation_errors' => [['code' => 'amount_error', 'param' => 'amount']]]]];
$decide($order, true);
check('no se pudo cobrar: queda un comentario', [info(fresh($order), 'state'), str_contains(notes(fresh($order)), 'Crea la factura a mano')], ['authorized', true]);
World::$faults['capture'] = ['lost'];
$decide($order, true);
check('respuesta perdida al cobrar: se comprueba', [info(fresh($order), 'state'), World::$payments['9002']['status']], ['captured', 'approved']);

$order = buy(cart());
check('factura parcial: no cobra una parte', [failure(fn() => $order->getPayment()->getMethodInstance()->capture($order->getPayment(), 6050.0)), info($order, 'state'), World::$payments['9003']['status']], ['Payway cobra la autorización completa. Factura el pedido entero.', 'authorized', 'pre_approved']);
$block = static function (?bool $isSecure = null) use ($order): array {
    $info = (new TestInfo())->setInfo($order->getPayment());
    return array_keys(($isSecure === null ? $info : $info->setIsSecureMode($isSecure))->getSpecificInformation());
};
$inAdmin = static fn(callable $task) => $om->get(\Magento\Framework\App\State::class)->emulateAreaCode('adminhtml', $task);
check('el panel muestra el detalle del pago', $inAdmin($block), ['Tarjeta', 'Cuotas', 'Estado en Payway', 'Cobrar antes del', 'ID en Payway', 'Referencia', 'BIN', 'Cupón', 'Autorización', 'Ambiente']);
check('el cliente y los correos solo ven tarjeta y cuotas', [$block(), $inAdmin(fn() => $block(true))], [['Tarjeta', 'Cuotas'], ['Tarjeta', 'Cuotas']]);

World::$config['clearsale_capture'] = '0';
$order = buy(cart());
$decide($order, true);
check('opción apagada: no cobra', info(fresh($order), 'state'), 'authorized');
$order->cancel();
check('cancelar desde el panel anula', [$order->getState(), World::$payments['9004']['status']], ['canceled', 'annulled']);
$order = buy(cart());
World::$faults['refund'] = [[400, []], [400, []]];
check('si no se puede anular, el pedido no se cancela', [str_contains(failure(fn() => $order->cancel()), 'no pudo anular'), $order->getState()], [true, 'processing']);
$order->getPayment()->setAdditionalInformation('authorized_at', time() - 16 * 86400);
$order->cancel();
check('autorización vencida: se puede cancelar', $order->getState(), 'canceled');

echo "El comercio y la tienda no coinciden\n";
reset_world(['payment_action' => 'authorize']);
$order = buy(cart());
check('Payway cobró al autorizar: queda avisado', [info($order, 'state'), str_contains(notes($order), 'no vuelve a cobrar')], ['captured', true]);
$order->getPayment()->capture(null);
check('facturar no cobra otra vez', [array_count_values(operations())['pay'], in_array('capture', operations(), true), charged()], [1, false, 1210000]);
check('facturar una parte: se rechaza', failure(fn() => $order->getPayment()->getMethodInstance()->capture($order->getPayment(), 6050.0)), 'Payway cobra la autorización completa. Factura el pedido entero.');
$order = buy(cart());
$order->setBaseTotalInvoiced(6050.0);
check('facturar lo que falta: se acepta', failure(fn() => $order->getPayment()->getMethodInstance()->capture($order->getPayment(), 6050.0)), '');
check('cancelar el resto de un pedido facturado en parte no devuelve todo', [str_contains(failure(fn() => $order->getPayment()->getMethodInstance()->cancel($order->getPayment())), 'nota de crédito'), World::$payments['9001']['status']], [true, 'approved']);
$order->setBaseTotalInvoiced(0);
$order->cancel();
check('cancelar sin facturar devuelve el dinero', World::$payments['9001']['status'], 'refunded');
reset_world();
World::$twoSteps = true;
$order = buy(cart());
check('comercio en dos pasos y tienda en uno: se cobra igual', [info($order, 'state'), World::$payments['9000']['status'], (float)$order->getBaseTotalPaid()], ['captured', 'approved', 12100.0]);
World::$faults['capture'] = [[400, []]];
check('si no puede cobrar, anula y rechaza', [str_contains(failure(fn() => buy(cart())), 'No se cobró'), World::$payments['9001']['status'], count(World::$attempts)], [true, 'annulled', 1]);

echo "Devoluciones con problemas\n";
reset_world();
$order = buy(cart());
World::$faults['refund'] = ['lost'];
refund($order, 6050.0, false);
check('respuesta perdida pero devuelto: se comprueba', [info($order, 'refunded_cents'), charged()], [605000, 605000]);
World::$faults['refund'] = ['down'];
check('sin confirmar: avisa y no lo da por hecho', [str_contains(failure(fn() => refund($order, 6050.0, true)), 'panel de Payway'), info($order, 'refunded_cents')], [true, 605000]);
$order = buy(cart());
World::$faults['refund'] = ['lost'];
refund($order, 12100.0, true);
check('devolución total con respuesta perdida: se comprueba por el estado', [info($order, 'refunded_cents'), World::$payments['9001']['status']], [1210000, 'refunded']);
$order = buy(cart());
$before = charged();
World::$payments['9002']['amount'] -= 300000; // Payway devolvió, pero Magento no llegó a guardarlo.
refund($order, 3000.0, false);
check('devolución repetida: se registra sin devolver de nuevo', [info($order, 'refunded_cents'), $before - charged(), str_contains(notes($order), 'solo se registró')], [300000, 300000, true]);
World::$payments['9002']['amount'] -= 12345;
check('Payway y el pedido no coinciden: no devuelve', [str_contains(failure(fn() => refund($order, 3000.0, false)), 'no coincide'), World::$payments['9002']['amount']], [true, 897655]);
World::$faults['query'] = ['down'];
check('Payway no responde antes de devolver: no devuelve', [str_contains(failure(fn() => refund($order, 3000.0, false)), 'No se devolvió nada'), World::$payments['9002']['amount']], [true, 897655]);

echo "Payway rechaza una operación\n";
$refused = [402, ['id' => 1, 'status' => 'rejected', 'status_details' => ['error' => ['type' => 'invalid_transaction', 'reason' => ['id' => 25, 'description' => 'NO EXISTE ORIGINAL']]]]];
reset_world();
$order = buy(cart());
World::$faults['refund'] = [$refused];
check('devolución rechazada: no se registra y dice el motivo', [str_contains(failure(fn() => refund($order, 12100.0, true)), 'NO EXISTE ORIGINAL'), info($order, 'refunded_cents'), charged()], [true, 0, 1210000]);
World::$faults['refund'] = [[200, ['id' => 1]]];
check('respuesta sin estado: tampoco', [str_contains(failure(fn() => refund($order, 12100.0, true)), 'no confirmó'), info($order, 'refunded_cents')], [true, 0]);
buy($quote = cart(), false);
World::$faults['refund'] = [$refused];
$om->get(PurchaseFailed::class)->execute(new Observer(['quote' => $quote]));
check('cobro sin pedido: sigue anotado', [count(array_filter(World::$attempts, static fn($row) => $row['quote_id'] === $quote->getId())), World::$payments['9001']['status']], [1, 'approved']);
World::$payments['9001']['status'] = 'accredited';
World::$faults['refund'] = [[201, ['id' => 2, 'status' => 'approved']]];
foreach (World::$attempts as &$row) { $row['created'] -= 700; }
unset($row);
$om->get(Attempts::class)->review();
check('acreditado sin pedido: también se devuelve', [World::$attempts, end(World::$requests)['operation']], [[], 'refund']);
reset_world(['payment_action' => 'authorize']);
World::$twoSteps = true;
$order = buy(cart());
World::$faults['refund'] = [$refused];
check('anulación rechazada: el pedido no se cancela', [str_contains(failure(fn() => $order->cancel()), 'no pudo anular'), $order->getState(), info($order, 'state')], [true, 'processing', 'authorized']);

echo "Datos que no vienen de Payway\n";
$forged = ['state' => 'captured', 'payment_id' => '1', 'cents' => 1210000, 'mode' => 'test', 'reference' => 'x'];
reset_world();
$quote = cart(array_diff_key(FORM, ['token' => 1]));
$quote->testPayment->setAdditionalInformation($forged + $quote->testPayment->getAdditionalInformation());
fill($quote, array_diff_key(FORM, ['token' => 1]));
check('estado inventado antes de elegir Payway: se borra', array_keys($quote->testPayment->getAdditionalInformation()), ['card', 'plan']);
$quote->testPayment->setAdditionalInformation($forged + $quote->testPayment->getAdditionalInformation());
check('estado inventado en el carrito: no compra sin tarjeta', [failure(fn() => buy($quote)), count(World::$payments)], ['Faltan datos de la tarjeta. Complétalos y vuelve a intentar.', 0]);
World::$faults['pay'] = [[201, ['id' => 5, 'status' => 'approved', 'amount' => 100]]];
World::$payments['5'] = ['id' => 5, 'status' => 'approved', 'amount' => 100, 'site_transaction_id' => 'x'];
$order = buy(cart());
check('Payway informa otro importe: avisa', str_contains(notes($order), 'importe informado (1,00)'), true);
reset_world();
World::$faults = ['pay' => ['lost'], 'query' => ['down', 'down']];
$order = buy(cart());
World::$payments['9000']['status'] = 'accredited';
$om->get(Orders::class)->confirmPending();
check('acreditado también es cobrado', [fresh($order)->getState(), info(fresh($order), 'state')], ['processing', 'captured']);

echo "Cuándo se ofrece\n";
$available = static function (string $code = 'csfm_payway', string $currency = 'ARS'): bool {
    global $om;
    $quote = cart();
    $quote->setData('quote_currency_code', $currency);
    $result = new DataObject(['is_available' => true]);
    $om->get(IsAvailable::class)->execute(new Observer(['result' => $result, 'quote' => $quote, 'method_instance' => new DataObject(['code' => $code])]));
    return $result->getData('is_available');
};
reset_world();
check('configurado', $available(), true);
check('otra moneda', $available('csfm_payway', 'USD'), false);
World::$config['environment'] = 'live';
check('producción sin claves', $available(), false);
World::$config += ['public_key_live' => 'p', 'private_key_live' => 's'];
check('producción con claves y HTTPS', $available(), true);
World::$baseUrl = 'http://tienda.example/';
check('producción sin HTTPS', $available(), false);
World::$config = ['cards' => '[]'] + World::$config;
World::$config['environment'] = 'test';
check('sin tarjetas', $available(), false);
check('otros medios de pago no cambian', $available('checkmo'), true);
$public = json_encode($om->get(\Csfm\Payway\Model\ConfigProvider::class)->getConfig());
check('el navegador recibe la clave pública y no la privada', [str_contains($public, 'publica'), str_contains($public, 'privada')], [true, false]);

echo $failures ? "$failures de $checks con error\n" : "Todo correcto: $checks comprobaciones\n";
exit($failures ? 1 : 0);
}
