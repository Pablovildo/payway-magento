<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\Config;
use Csfm\Payway\Model\Fee;
use Csfm\Payway\Model\Payments;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Prepara el pedido antes de cobrar: pasa el recargo del carrito y descarta datos de cobro ajenos.
 */
class CopyFee implements ObserverInterface
{
    private Payments $payments;

    public function __construct(Payments $payments)
    {
        $this->payments = $payments;
    }

    public function execute(Observer $observer): void
    {
        $quote = $observer->getData('quote');
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        foreach ([Fee::FIELD, Fee::BASE_FIELD] as $field) {
            $observer->getData('order')->setData($field, (float)$address->getData($field));
        }
        $payment = $observer->getData('order')->getPayment();
        if ($payment && $payment->getMethod() === Config::CODE) {
            $this->payments->clean($payment);
        }
    }
}
