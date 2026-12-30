<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\CheckoutCard;
use Csfm\Payway\Model\Payments;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote\Payment;

/**
 * Recibe lo que envía el formulario: la tarjeta y el plan se guardan en el carrito; el token, solo en memoria.
 */
class AssignData implements ObserverInterface
{
    private CheckoutCard $card;
    private Payments $payments;

    public function __construct(CheckoutCard $card, Payments $payments)
    {
        $this->card = $card;
        $this->payments = $payments;
    }

    public function execute(Observer $observer): void
    {
        $payment = $observer->getData('payment_model');
        $input = $observer->getData('data');
        if (!$payment instanceof Payment || !$input instanceof DataObject || !$payment->getQuote()) {
            return;
        }
        $this->payments->clean($payment);
        $data = $input->getData(PaymentInterface::KEY_ADDITIONAL_DATA);
        $quote = $payment->getQuote();
        // Al elegir el medio de pago, Magento envía solo su código: el plan guardado sigue valiendo.
        if (is_array($data) && isset($data['card'])) {
            $this->card->remember((int)$quote->getId(), $data);
            foreach (['card', 'plan'] as $field) {
                $value = $data[$field] ?? 0;
                $payment->setAdditionalInformation($field, is_scalar($value) ? (int)$value : 0);
            }
        }
        // Magento calculó los totales antes de conocer el plan: se repite para sumar o quitar el recargo.
        $quote->setTotalsCollectedFlag(false)->collectTotals();
    }
}
