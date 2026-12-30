<?php
declare(strict_types=1);

namespace Csfm\Payway\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Payment\Model\MethodInterface;

class PaymentAction implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => MethodInterface::ACTION_AUTHORIZE_CAPTURE, 'label' => __('Al comprar')],
            ['value' => MethodInterface::ACTION_AUTHORIZE, 'label' => __('Después: autorizar y cobrar al facturar')],
        ];
    }
}
