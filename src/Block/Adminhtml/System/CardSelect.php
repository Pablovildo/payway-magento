<?php
declare(strict_types=1);

namespace Csfm\Payway\Block\Adminhtml\System;

use Csfm\Payway\Model\Cards;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Lista de medios de pago de Payway.
 */
class CardSelect extends Select
{
    private Cards $cards;

    public function __construct(Context $context, Cards $cards, array $data = [])
    {
        parent::__construct($context, $data);
        $this->cards = $cards;
    }

    public function setInputName(string $value): self
    {
        return $this->setData('name', $value);
    }

    public function _toHtml()
    {
        if (!$this->getOptions()) {
            foreach ($this->cards->names() as $id => $name) {
                $this->addOption($id, $name);
            }
        }
        return parent::_toHtml();
    }
}
