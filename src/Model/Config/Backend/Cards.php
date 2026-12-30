<?php
declare(strict_types=1);

namespace Csfm\Payway\Model\Config\Backend;

use Csfm\Payway\Model\Cards as CardList;
use Magento\Config\Model\Config\Backend\Serialized\ArraySerialized;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;

/**
 * Valida los planes antes de guardarlos.
 */
class Cards extends ArraySerialized
{
    private CardList $cards;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        CardList $cards,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, null, null, $data);
        $this->cards = $cards;
    }

    public function beforeSave()
    {
        $rows = $this->getValue();
        $seen = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int)($row['card'] ?? 0);
            $name = $this->cards->name($id);
            if (isset($seen[$id])) {
                throw new LocalizedException(__('Payway: %1 está repetida.', $name));
            }
            if (!$this->cards->parse($id, (string)($row['plans'] ?? ''))) {
                throw new LocalizedException(__(
                    'Payway: los planes de %1 no son válidos. Ejemplo: 1, 3, 6:1.15. Las tarjetas de débito y prepagas solo admiten 1.',
                    $name
                ));
            }
            $seen[$id] = true;
        }
        return parent::beforeSave();
    }
}
