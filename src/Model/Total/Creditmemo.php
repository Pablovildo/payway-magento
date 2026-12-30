<?php
declare(strict_types=1);

namespace Csfm\Payway\Model\Total;

use Csfm\Payway\Model\Fee;
use Magento\Sales\Model\Order\Creditmemo as Document;
use Magento\Sales\Model\Order\Creditmemo\Total\AbstractTotal;

/**
 * Devuelve el recargo en proporción a los productos. La última nota de crédito devuelve el resto.
 */
class Creditmemo extends AbstractTotal
{
    public function collect(Document $creditmemo)
    {
        $order = $creditmemo->getOrder();
        $subtotal = (float)$order->getBaseSubtotal();
        $share = $subtotal > 0 && !$creditmemo->isLast() ? (float)$creditmemo->getBaseSubtotal() / $subtotal : 1;
        foreach ([Fee::FIELD => 'grand_total', Fee::BASE_FIELD => 'base_grand_total'] as $field => $total) {
            $left = 0.0;
            if ((float)$order->getData($field) > 0) {
                foreach ($order->getInvoiceCollection() as $invoice) {
                    $left += $invoice->isCanceled() ? 0 : (float)$invoice->getData($field);
                }
                foreach ($order->getCreditmemosCollection() as $previous) {
                    if ($previous !== $creditmemo && $previous->getId() && $previous->getState() != Document::STATE_CANCELED) {
                        $left -= (float)$previous->getData($field);
                    }
                }
            }
            $fee = $share < 1 ? min($left, (float)$order->getData($field) * $share) : $left;
            $fee = round(max(0, $fee), 2);
            $creditmemo->setData($field, $fee);
            $creditmemo->setData($total, (float)$creditmemo->getData($total) + $fee);
        }
        return $this;
    }
}
