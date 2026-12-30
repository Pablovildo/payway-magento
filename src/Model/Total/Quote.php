<?php
declare(strict_types=1);

namespace Csfm\Payway\Model\Total;

use Csfm\Payway\Model\Config;
use Csfm\Payway\Model\Fee;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote as Cart;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;

/**
 * Suma el recargo del plan elegido.
 *
 * Es el último cálculo: el recargo se aplica sobre lo que se cobra con la tarjeta,
 * ya descontados el crédito de la tienda, los puntos y las tarjetas de regalo.
 */
class Quote extends AbstractTotal
{
    private Config $config;
    private Fee $fee;

    public function __construct(Config $config, Fee $fee)
    {
        $this->config = $config;
        $this->fee = $fee;
        $this->setCode(Fee::FIELD);
    }

    public function collect(Cart $quote, ShippingAssignmentInterface $shippingAssignment, Total $total)
    {
        parent::collect($quote, $shippingAssignment, $total);
        $total->setData(Fee::FIELD, 0.0)->setData(Fee::BASE_FIELD, 0.0);
        $payment = $quote->getPayment();
        if (!$shippingAssignment->getItems() || $payment->getMethod() !== Config::CODE) {
            return $this;
        }
        $plan = $this->config->plan(
            (int)$payment->getAdditionalInformation('card'),
            (int)$payment->getAdditionalInformation('plan'),
            (int)$quote->getStoreId()
        );
        if ($plan && $plan['rate'] > 1) {
            $fee = $this->fee->calculate((float)$total->getGrandTotal(), $plan['rate']);
            $base = $this->fee->calculate((float)$total->getBaseGrandTotal(), $plan['rate']);
            $total->setData(Fee::FIELD, $fee)->setData(Fee::BASE_FIELD, $base);
            $total->setGrandTotal($total->getGrandTotal() + $fee);
            $total->setBaseGrandTotal($total->getBaseGrandTotal() + $base);
        }
        return $this;
    }

    public function fetch(Cart $quote, Total $total)
    {
        $fee = (float)$total->getData(Fee::FIELD);
        return $fee > 0 ? ['code' => Fee::FIELD, 'title' => $this->fee->label(), 'value' => $fee] : null;
    }
}
