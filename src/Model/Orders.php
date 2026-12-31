<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Csfm\Payway\Observer\ReturnCoupon;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Sales\Model\Service\InvoiceService;

/**
 * Cambios automáticos en pedidos: confirmar pagos pendientes y aplicar la decisión de ClearSale.
 */
class Orders
{
    /** Avisa que se confirmó un pago pendiente. ClearSale retiene el pedido en ese momento. */
    public const EVENT_CONFIRMED = 'csfm_payway_confirmed';

    /** Los pagos sin confirmar se consultan seguido durante la primera hora; después, una vez por hora. */
    private const FAST_SECONDS = 3600;
    private const MAX_SECONDS = 3 * 86400;

    /** Hasta cuándo se busca un pedido sin aviso, por si el cron estuvo detenido. */
    private const NOTICE_SECONDS = 30 * 86400;

    /** Espera máxima para aplicar una decisión si otro proceso usa el pedido. */
    private const LOCK_SECONDS = 10;

    private OrderFactory $orderFactory;
    private OrderResource $orderResource;
    private CollectionFactory $collectionFactory;
    private InvoiceService $invoices;
    private TransactionFactory $transactionFactory;
    private LockManagerInterface $locks;
    private InvoiceSender $sender;
    private ManagerInterface $events;
    private Log $log;

    public function __construct(
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        CollectionFactory $collectionFactory,
        InvoiceService $invoices,
        TransactionFactory $transactionFactory,
        LockManagerInterface $locks,
        InvoiceSender $sender,
        ManagerInterface $events,
        Log $log
    ) {
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->collectionFactory = $collectionFactory;
        $this->invoices = $invoices;
        $this->transactionFactory = $transactionFactory;
        $this->locks = $locks;
        $this->sender = $sender;
        $this->events = $events;
        $this->log = $log;
    }

    /** Consulta los pagos que quedaron sin confirmar. */
    public function confirmPending(): void
    {
        foreach ($this->pendingIds() as $orderId) {
            $confirmed = null;
            $this->change((int)$orderId, function (Order $order) use (&$confirmed): void {
                $payment = $order->getPayment();
                if ($order->getState() !== Order::STATE_PAYMENT_REVIEW
                    || $payment->getAdditionalInformation('state') !== Payments::PENDING
                    || $payment->getAdditionalInformation('gave_up')
                ) {
                    return; // Alguien lo resolvió desde el panel, o ya se avisó que hay que revisarlo.
                }
                $payment->update(true);
                if ($payment->getIsTransactionApproved() || $payment->getIsTransactionDenied()) {
                    $this->orderResource->save($order);
                    $confirmed = $payment->getIsTransactionApproved() ? $order : null;
                } elseif (time() - (int)strtotime($order->getCreatedAt() . ' UTC') > self::MAX_SECONDS) {
                    $this->giveUp((int)$order->getId());
                }
            });
            if ($confirmed) {
                // Fuera del bloqueo: quien escucha puede tomar los suyos.
                $this->events->dispatch(self::EVENT_CONFIRMED, ['order' => $confirmed]);
            }
        }
    }

    /**
     * Cobra o anula una autorización. Un pago ya cobrado al comprar no se devuelve solo.
     *
     * @throws \RuntimeException Si no se pudo aplicar ni avisar en el pedido: ClearSale repite el aviso
     */
    public function decide(int $orderId, bool $isApproved): void
    {
        $isNoted = false;
        $isDone = $this->change($orderId, function (Order $order) use ($isApproved, &$isNoted): void {
            if ($order->getPayment()->getAdditionalInformation('state') !== Payments::AUTHORIZED) {
                return;
            }
            try {
                $isApproved ? $this->invoice($order) : $this->cancel($order);
            } catch (\Exception $e) {
                $fresh = $this->load((int)$order->getId());
                $fresh->addCommentToStatusHistory((string)($isApproved
                    ? __('Payway: no se pudo cobrar tras la aprobación de ClearSale. Crea la factura a mano. %1', $e->getMessage())
                    : __('Payway: no se pudo anular tras el rechazo de ClearSale. Cancela el pedido a mano. %1', $e->getMessage())));
                $this->orderResource->save($fresh);
                $isNoted = true;
                throw $e;
            }
        }, self::LOCK_SECONDS);
        if (!$isDone && !$isNoted) {
            throw new \RuntimeException('Payway: la decisión no se pudo aplicar.');
        }
    }

    /** Deja de consultar un pago y lo avisa una sola vez. */
    private function giveUp(int $orderId): void
    {
        $order = $this->load($orderId);
        $order->getPayment()->setAdditionalInformation('gave_up', true);
        $order->addCommentToStatusHistory((string)__(
            'Payway: el pago sigue sin confirmarse después de tres días y no se consultará más. '
            . 'Revísalo en el panel de Payway y usa "Get Payment Update".'
        ));
        $this->orderResource->save($order);
    }

    private function invoice(Order $order): void
    {
        if (!$order->canInvoice()) {
            return;
        }
        $invoice = $this->invoices->prepareInvoice($order);
        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
        $invoice->register();
        $this->transactionFactory->create()->addObject($invoice)->addObject($order)->save();
        try {
            $this->sender->send($invoice); // Magento solo lo envía si ese correo está activado.
        } catch (\Throwable $e) {
            // Ya se cobró: un problema con el correo no lo deshace.
            $this->log->error('del pedido ' . $order->getId(), 'correo de la factura. ' . $e->getMessage());
        }
    }

    private function cancel(Order $order): void
    {
        if ($order->canUnhold()) {
            $order->unhold();
        }
        if ($order->canCancel()) {
            $order->cancel();
            $order->setData(ReturnCoupon::FLAG, true);
            $this->orderResource->save($order);
        }
    }

    /**
     * Un solo proceso por pedido, con los datos leídos después de tomar el bloqueo.
     *
     * @return bool false si otro proceso usa el pedido o la tarea falló
     */
    private function change(int $orderId, callable $task, int $wait = 0): bool
    {
        $name = 'csfm_payway_' . $orderId;
        if (!$this->locks->lock($name, $wait)) {
            return false;
        }
        $level = $this->orderResource->getConnection()->getTransactionLevel();
        try {
            $order = $this->load($orderId);
            if ($order->getId()) {
                $task($order);
            }
        } catch (\Throwable $e) {
            // Un pedido con problemas no frena a los demás.
            while ($this->orderResource->getConnection()->getTransactionLevel() > $level) {
                $this->orderResource->rollBack(); // Magento la deja abierta si otra extensión lanza un Error.
            }
            $this->log->error("del pedido $orderId", $e->getMessage());
            return false;
        } finally {
            $this->locks->unlock($name);
        }
        return true;
    }

    /** Siempre desde la base: el repositorio de Magento devuelve copias en memoria. */
    private function load(int $orderId): Order
    {
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);
        return $order;
    }

    private function pendingIds(): array
    {
        $isHourly = (int)date('i') < 5;
        $collection = $this->collectionFactory->create()
            ->addFieldToFilter('main_table.state', Order::STATE_PAYMENT_REVIEW)
            ->addFieldToFilter('main_table.created_at', [
                'from' => gmdate('Y-m-d H:i:s', time() - ($isHourly ? self::NOTICE_SECONDS : self::FAST_SECONDS)),
            ])
            ->setOrder('main_table.created_at', 'DESC')
            ->setPageSize(100);
        $collection->getSelect()->join(
            ['payment' => $collection->getTable('sales_order_payment')],
            'payment.parent_id = main_table.entity_id',
            []
        )->where('payment.method = ?', Config::CODE);
        return $collection->getColumnValues('entity_id');
    }
}
