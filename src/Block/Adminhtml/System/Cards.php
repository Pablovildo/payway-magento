<?php
declare(strict_types=1);

namespace Csfm\Payway\Block\Adminhtml\System;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\DataObject;

/**
 * Tabla de tarjetas y planes de cuotas en los ajustes.
 */
class Cards extends AbstractFieldArray
{
    private ?CardSelect $select = null;

    protected function _prepareToRender()
    {
        $this->addColumn('card', ['label' => __('Tarjeta'), 'renderer' => $this->select()]);
        $this->addColumn('plans', ['label' => __('Planes de cuotas'), 'class' => 'required-entry admin__control-text']);
        $this->_addAfter = false;
        $this->_addButtonLabel = __('Agregar tarjeta');
    }

    protected function _prepareArrayRow(DataObject $row)
    {
        $hash = $this->select()->calcOptionHash($row->getData('card'));
        $row->setData('option_extra_attrs', ['option_' . $hash => 'selected="selected"']);
    }

    private function select(): CardSelect
    {
        if (!$this->select) {
            $data = ['data' => ['is_render_to_js_template' => true]];
            $this->select = $this->getLayout()->createBlock(CardSelect::class, '', $data);
            $this->select->setClass('admin__control-select');
        }
        return $this->select;
    }
}
