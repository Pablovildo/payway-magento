<?php
declare(strict_types=1);

namespace Csfm\Payway\Model\Total;

use Csfm\Payway\Model\Fee;
use Magento\Sales\Model\Order\Invoice as Document;
use Magento\Sales\Model\Order\Invoice\Total\AbstractTotal;

/**
 * Suma a la factura el recargo que falta facturar.
 */
class Invoice extends AbstractTotal
{
    public function collect(Document $invoice)
    {
        foreach ([Fee::FIELD => 'grand_total', Fee::BASE_FIELD => 'base_grand_total'] as $field => $total) {
            $fee = (float)$invoice->getOrder()->getData($field);
            foreach ($fee > 0 ? $invoice->getOrder()->getInvoiceCollection() : [] as $previous) {
                if ($previous !== $invoice && $previous->getId() && !$previous->isCanceled()) {
                    $fee -= (float)$previous->getData($field);
                }
            }
            $fee = round(max(0, $fee), 2);
            $invoice->setData($field, $fee);
            $invoice->setData($total, (float)$invoice->getData($total) + $fee);
        }
        return $this;
    }
}
