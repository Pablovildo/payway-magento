<?php
declare(strict_types=1);

namespace Csfm\Payway\Gateway;

use Csfm\Payway\Model\Payments;
use Magento\Payment\Gateway\CommandInterface;

/**
 * Une las operaciones de Magento con Payments. Cada operación es un virtualType en di.xml.
 */
class Command implements CommandInterface
{
    private Payments $payments;
    private string $operation;

    public function __construct(Payments $payments, string $operation)
    {
        $this->payments = $payments;
        $this->operation = $operation;
    }

    public function execute(array $commandSubject)
    {
        $payment = $commandSubject['payment']->getPayment();
        $amount = (float)($commandSubject['amount'] ?? 0);
        switch ($this->operation) {
            case 'authorize':
                $this->payments->authorize($payment, $amount);
                break;
            case 'capture':
                $this->payments->capture($payment, $amount);
                break;
            case 'void':
                $this->payments->void($payment);
                break;
            case 'refund':
                $this->payments->refund($payment, $amount);
                break;
            case 'fetch':
                $this->payments->fetch($payment);
                break;
        }
        return null;
    }
}
