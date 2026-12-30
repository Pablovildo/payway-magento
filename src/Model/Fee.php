<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

/**
 * Costo de financiación de los planes con recargo.
 */
class Fee
{
    /** Columna en direcciones del carrito, pedidos, facturas y notas de crédito. */
    public const FIELD = 'csfm_payway_fee';
    public const BASE_FIELD = 'base_csfm_payway_fee';

    /** El navegador calcula lo mismo en card-form.js. */
    public function calculate(float $amount, float $rate): float
    {
        return $amount > 0 ? round($amount * ($rate - 1), 2) : 0.0;
    }

    public function label(): string
    {
        return (string)__('Costo de financiación');
    }
}
