<?php
declare(strict_types=1);

namespace Csfm\Payway\Plugin;

use Csfm\Payway\Model\Fee;
use Magento\Framework\DataObject;
use Magento\Sales\Block\Order\Totals;

/**
 * Muestra el recargo en los totales del pedido, la factura y la nota de crédito: panel, cuenta del cliente y correos.
 */
class ShowFee
{
    private Fee $fee;

    public function __construct(Fee $fee)
    {
        $this->fee = $fee;
    }

    /** @param string|null $area */
    public function beforeGetTotals(Totals $block, $area = null): void
    {
        $source = $block->getSource();
        $value = $source ? (float)$source->getData(Fee::FIELD) : 0.0;
        if ($value > 0 && $block->getTotal('grand_total') && !$block->getTotal(Fee::FIELD)) {
            $block->addTotalBefore(new DataObject([
                'code' => Fee::FIELD,
                'value' => $value,
                'base_value' => (float)$source->getData(Fee::BASE_FIELD),
                'label' => $this->fee->label(),
            ]), 'grand_total');
        }
    }
}
