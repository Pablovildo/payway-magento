<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\Fee;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Pasa el recargo del carrito al pedido antes de cobrar.
 */
class CopyFee implements ObserverInterface
{
    public function execute(Observer $observer): void
    {
        $quote = $observer->getData('quote');
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        foreach ([Fee::FIELD, Fee::BASE_FIELD] as $field) {
            $observer->getData('order')->setData($field, (float)$address->getData($field));
        }
    }
}
