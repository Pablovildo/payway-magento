<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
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
    /** Los pagos sin confirmar se consultan seguido durante la primera hora; después, una vez por hora. */
    private const FAST_SECONDS = 3600;
    private const MAX_SECONDS = 3 * 86400;

    private OrderFactory $orderFactory;
    private OrderResource $orderResource;
    private CollectionFactory $collectionFactory;
    private InvoiceService $invoices;
    private TransactionFactory $transactionFactory;
    private LockManagerInterface $locks;
    private Log $log;

    public function __construct(
        OrderFactory $orderFactory,
        OrderResource $orderResource,
        CollectionFactory $collectionFactory,
        InvoiceService $invoices,
        TransactionFactory $transactionFactory,
        LockManagerInterface $locks,
        Log $log
    ) {
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->collectionFactory = $collectionFactory;
        $this->invoices = $invoices;
        $this->transactionFactory = $transactionFactory;
        $this->locks = $locks;
        $this->log = $log;
    }

    /** Consulta los pagos que quedaron sin confirmar. */
    public function confirmPending(): void
    {
        foreach ($this->pendingIds() as $orderId) {
            $this->change((int)$orderId, function (Order $order): void {
                $payment = $order->getPayment();
                if ($order->getState() !== Order::STATE_PAYMENT_REVIEW
                    || $payment->getAdditionalInformation('state') !== Payments::PENDING
                ) {
                    return; // Alguien lo resolvió desde el panel.
                }
                $payment->update(true);
                if ($payment->getIsTransactionApproved() || $payment->getIsTransactionDenied()) {
                    $this->orderResource->save($order);
                }
            });
        }
    }

    /** Cobra o anula una autorización. Un pago ya cobrado al comprar no se devuelve solo. */
    public function decide(int $orderId, bool $isApproved): void
    {
        $this->change($orderId, function (Order $order) use ($isApproved): void {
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
                throw $e;
            }
        });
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
    }

    private function cancel(Order $order): void
    {
        if ($order->canUnhold()) {
            $order->unhold();
        }
        if ($order->canCancel()) {
            $order->cancel();
            $this->orderResource->save($order);
        }
    }

    /** Un solo proceso por pedido, con los datos leídos después de tomar el bloqueo. */
    private function change(int $orderId, callable $task): void
    {
        $name = 'csfm_payway_' . $orderId;
        if (!$this->locks->lock($name, 0)) {
            return;
        }
        try {
            $order = $this->load($orderId);
            if ($order->getId()) {
                $task($order);
            }
        } catch (\Throwable $e) {
            // Un pedido con problemas no frena a los demás.
            $this->log->error("del pedido $orderId", $e->getMessage());
        } finally {
            $this->locks->unlock($name);
        }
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
                'from' => gmdate('Y-m-d H:i:s', time() - ($isHourly ? self::MAX_SECONDS : self::FAST_SECONDS)),
            ])
            ->setPageSize(100);
        $collection->getSelect()->join(
            ['payment' => $collection->getTable('sales_order_payment')],
            'payment.parent_id = main_table.entity_id',
            []
        )->where('payment.method = ?', Config::CODE);
        return $collection->getColumnValues('entity_id');
    }
}
