<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\Config;
use Csfm\Payway\Model\Orders;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * El módulo de ClearSale liberó o rechazó un pedido: cobra o anula su autorización.
 */
class ClearSaleDecision implements ObserverInterface
{
    private Config $config;
    private Orders $orders;

    public function __construct(Config $config, Orders $orders)
    {
        $this->config = $config;
        $this->orders = $orders;
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        if ($order->getPayment()->getMethod() === Config::CODE
            && $this->config->isOn('clearsale_capture', (int)$order->getStoreId())
        ) {
            $this->orders->decide((int)$order->getId(), (bool)$observer->getData('is_approved'));
        }
    }
}
