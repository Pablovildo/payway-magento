<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\Attempts;
use Csfm\Payway\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * La compra falló después de cobrar: devuelve el pago ya mismo. Si no puede, lo hace la tarea programada.
 */
class PurchaseFailed implements ObserverInterface
{
    private Attempts $attempts;

    public function __construct(Attempts $attempts)
    {
        $this->attempts = $attempts;
    }

    public function execute(Observer $observer): void
    {
        $quote = $observer->getData('quote');
        if ($quote->getPayment()->getMethod() === Config::CODE) {
            $this->attempts->settle((int)$quote->getId());
        }
    }
}
