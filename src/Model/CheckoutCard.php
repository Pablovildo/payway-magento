<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

/**
 * Token y datos del titular del pago en curso.
 *
 * Viven solo en memoria, dentro de la petición que confirma la compra: nunca llegan a la base de datos.
 */
class CheckoutCard
{
    /** @var array[] */
    private array $cards = [];

    /**
     * Guarda los datos si están completos y tienen el formato esperado.
     *
     * @param array $data Campos que envía el formulario
     */
    public function remember(int $quoteId, array $data): void
    {
        unset($this->cards[$quoteId]);
        $patterns = [
            'token' => '/^[A-Za-z0-9-]{8,36}$/D',
            'bin' => '/^\d{6}$/D',
            'last_four_digits' => '/^\d{4}$/D',
            'cc_exp_month' => '/^(0[1-9]|1[0-2])$/D',
            'cc_exp_year' => '/^\d{2}$/D',
        ];
        $card = [];
        foreach ($patterns as $field => $pattern) {
            $value = $data[$field] ?? '';
            if (!is_scalar($value) || !preg_match($pattern, (string)$value)) {
                return;
            }
            $card[$field] = (string)$value;
        }
        $this->cards[$quoteId] = $card;
    }

    /** Un token sirve para un solo intento. */
    public function take(int $quoteId): ?array
    {
        $card = $this->cards[$quoteId] ?? null;
        unset($this->cards[$quoteId]);
        return $card;
    }
}
