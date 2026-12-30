<?php
declare(strict_types=1);

namespace Csfm\Payway\Model\Config\Source;

use Csfm\Payway\Model\Config;
use Magento\Framework\Data\OptionSourceInterface;

class Environment implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::TEST, 'label' => __('Pruebas')],
            ['value' => Config::LIVE, 'label' => __('Producción')],
        ];
    }
}
