<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\Log;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\SalesRule\Model\Coupon\UpdateCouponUsages;

/**
 * Este módulo canceló un pedido: devuelve el uso del cupón una vez guardado el cambio.
 *
 * Magento solo lo hace con el botón "Cancel", no cuando el medio de pago rechaza un pago pendiente.
 */
class ReturnCoupon implements ObserverInterface
{
    public const FLAG = 'csfm_payway_return_coupon';

    private UpdateCouponUsages $coupons;
    private Log $log;

    public function __construct(UpdateCouponUsages $coupons, Log $log)
    {
        $this->coupons = $coupons;
        $this->log = $log;
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        if (!$order->getData(self::FLAG)) {
            return;
        }
        $order->unsetData(self::FLAG);
        if ($order->getState() !== Order::STATE_CANCELED) {
            return;
        }
        try {
            $this->coupons->execute($order, false);
        } catch (\Exception $e) {
            // El pedido ya está cancelado: no se deshace por esto.
            $this->log->error('del pedido ' . $order->getId(), 'cupón. ' . $e->getMessage());
        }
    }
}
