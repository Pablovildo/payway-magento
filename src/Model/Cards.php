<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

/**
 * Medios de pago de Payway y planes de cuotas.
 */
class Cards
{
    private const CREDIT = 'credit';
    private const DEBIT = 'debit';
    private const PREPAID = 'prepaid';

    /** ID de Payway => nombre, red y tipo. Tabla oficial "Medios de pago". */
    private const METHODS = [
        1 => ['Visa Crédito', 'visa', self::CREDIT],
        31 => ['Visa Débito', 'visa', self::DEBIT],
        114 => ['Visa Prepaga', 'visa', self::PREPAID],
        104 => ['Mastercard Crédito', 'mastercard', self::CREDIT],
        105 => ['Mastercard Débito', 'mastercard', self::DEBIT],
        116 => ['Mastercard Prepaga', 'mastercard', self::PREPAID],
        118 => ['Mastercard Crédito (Fiserv)', 'mastercard', self::CREDIT],
        133 => ['Mastercard Débito (Fiserv)', 'mastercard', self::DEBIT],
        142 => ['Mastercard Prepaga (Fiserv)', 'mastercard', self::PREPAID],
        106 => ['Maestro', 'maestro', self::DEBIT],
        136 => ['Maestro (Fiserv)', 'maestro', self::DEBIT],
        65 => ['American Express', 'amex', self::CREDIT],
        111 => ['American Express (Payway)', 'amex', self::CREDIT],
        63 => ['Cabal', 'cabal', self::CREDIT],
        108 => ['Cabal Débito', 'cabal', self::DEBIT],
        120 => ['Cabal (Fiserv)', 'cabal', self::CREDIT],
        24 => ['Naranja', 'other', self::CREDIT],
        8 => ['Diners', 'diners', self::CREDIT],
        135 => ['Diners (Fiserv)', 'diners', self::CREDIT],
        139 => ['Discover', 'other', self::CREDIT],
        30 => ['Argencard', 'other', self::CREDIT],
        121 => ['Argencard (Fiserv)', 'other', self::CREDIT],
        42 => ['Nativa', 'other', self::CREDIT],
        109 => ['Nativa (Payway)', 'other', self::CREDIT],
        137 => ['Nativa (Fiserv)', 'other', self::CREDIT],
        23 => ['Tarjeta Shopping', 'other', self::CREDIT],
        43 => ['Cencosud', 'other', self::CREDIT],
        44 => ['Carrefour', 'other', self::CREDIT],
        55 => ['Patagonia 365', 'other', self::CREDIT],
        144 => ['Patagonia 365 (Payway)', 'other', self::CREDIT],
        128 => ['Patagonia 365 (Fiserv)', 'other', self::CREDIT],
        103 => ['Favacard', 'other', self::CREDIT],
        38 => ['Credimás', 'other', self::CREDIT],
        39 => ['Nevada', 'other', self::CREDIT],
        59 => ['Tuya', 'other', self::CREDIT],
        145 => ['Tuya (Payway)', 'other', self::CREDIT],
        130 => ['Tuya (Fiserv)', 'other', self::CREDIT],
        61 => ['La Anónima', 'other', self::CREDIT],
        62 => ['CrediGuía', 'other', self::CREDIT],
        138 => ['CrediGuía (Payway)', 'other', self::CREDIT],
        131 => ['CrediGuía (Fiserv)', 'other', self::CREDIT],
        64 => ['Sol', 'other', self::CREDIT],
        143 => ['Sol (Payway)', 'other', self::CREDIT],
        132 => ['Sol (Fiserv)', 'other', self::CREDIT],
        29 => ['Italcred', 'other', self::CREDIT],
        34 => ['CoopePlus', 'other', self::CREDIT],
        37 => ['Nexo', 'other', self::CREDIT],
        45 => ['PymeNación', 'other', self::CREDIT],
        50 => ['BBPS', 'other', self::CREDIT],
        52 => ['Qida', 'other', self::CREDIT],
        54 => ['Grupar', 'other', self::CREDIT],
        56 => ['Club Día', 'other', self::CREDIT],
        113 => ['SuCrédito', 'other', self::CREDIT],
        115 => ['Consumax', 'other', self::CREDIT],
        141 => ['Milenia', 'other', self::CREDIT],
    ];

    /** @return string[] ID => nombre */
    public function names(): array
    {
        return array_map(static fn(array $method): string => $method[0], self::METHODS);
    }

    public function name(int $methodId): string
    {
        return self::METHODS[$methodId][0] ?? (string)$methodId;
    }

    /**
     * Tarjetas activas con sus planes.
     *
     * Con un plugin sobre este método se pueden cambiar. El navegador y el cobro usan la misma lista.
     *
     * @param string $json Filas guardadas en los ajustes: card y plans
     * @return array[] ID => name, network y plans (código => count, code, rate)
     */
    public function enabled(string $json): array
    {
        $cards = [];
        $rows = json_decode($json, true);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = (int)($row['card'] ?? 0);
            $plans = $this->parse($id, (string)($row['plans'] ?? ''));
            if ($plans) {
                $cards[$id] = ['name' => self::METHODS[$id][0], 'network' => self::METHODS[$id][1], 'plans' => $plans];
            }
        }
        return $cards;
    }

    /**
     * Lee los planes de una tarjeta: "1, 3, 6:1.15, 3=13:1.05".
     *
     * Cada plan es cuotas[=código de Payway][:coeficiente].
     *
     * @return array[]|null Planes por código, o null si no son válidos
     */
    public function parse(int $methodId, string $text): ?array
    {
        if (!isset(self::METHODS[$methodId])) {
            return null;
        }
        $plans = [];
        foreach (preg_split('/,\s+|[\s;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            // "1,3,6" es una lista; "6:1,15" es un coeficiente con coma decimal.
            foreach (strpos($part, ':') === false ? explode(',', $part) : [$part] as $plan) {
                if (!preg_match('/^(\d{1,2})(?:=(\d{1,2}))?(?::(\d(?:[.,]\d{1,4})?))?$/', $plan, $match)) {
                    return null;
                }
                $count = (int)$match[1];
                $code = ($match[2] ?? '') !== '' ? (int)$match[2] : $count;
                $rate = isset($match[3]) ? (float)str_replace(',', '.', $match[3]) : 1.0;
                $isCredit = self::METHODS[$methodId][2] === self::CREDIT;
                if ($count < 1 || $code < 1 || $rate < 1 || isset($plans[$code]) || (!$isCredit && $count !== 1)) {
                    return null;
                }
                $plans[$code] = ['count' => $count, 'code' => $code, 'rate' => $rate];
            }
        }
        return $plans ?: null;
    }
}
