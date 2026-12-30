<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Csfm\Payway\Exception\ApiException;

/**
 * Textos para el cliente y para el comercio según la respuesta de Payway.
 */
class Messages
{
    /** Motivos de rechazo de la tabla oficial, agrupados por lo que puede hacer el cliente. */
    private const REASONS = [
        'call' => [1, 2, 7, 60, 76],
        'invalid' => [8, 14, 39, 49, 56],
        'expired' => [33, 54],
        'funds' => [51],
        'limit' => [61, 65],
        'installments' => [45, 46, 47, 48],
        'retry' => [28, 68, 91, 96],
    ];

    /** Mensaje de un pago rechazado. */
    public function forRejection(array $payment): string
    {
        $id = (int)($payment['status_details']['error']['reason']['id'] ?? 0);
        $texts = [
            'call' => (string)__('El banco pide que autorices la compra. Comunícate con el emisor de tu tarjeta y vuelve a intentar.'),
            'invalid' => (string)__('Los datos no corresponden a una tarjeta válida. Revísalos y vuelve a intentar.'),
            'expired' => (string)__('La tarjeta está vencida. Usa otra.'),
            'funds' => (string)__('La tarjeta no tiene fondos suficientes. Usa otra.'),
            'limit' => (string)__('La compra supera el límite de la tarjeta. Usa otra o comunícate con el emisor.'),
            'installments' => (string)__('La tarjeta no permite esa cantidad de cuotas. Elige otra.'),
            'retry' => (string)__('El banco no responde en este momento. No se cobró. Vuelve a intentar en unos minutos.'),
        ];
        foreach (self::REASONS as $group => $ids) {
            if (in_array($id, $ids, true)) {
                return $texts[$group];
            }
        }
        return (string)__('El pago fue rechazado. Usa otra tarjeta o comunícate con el emisor.');
    }

    /** Mensaje de un pago que Payway no llegó a procesar. */
    public function forError(ApiException $e): string
    {
        if (in_array($e->param(), ['bin', 'payment_method_id'], true)) {
            return (string)__('El número no corresponde a la tarjeta elegida. Revisa si es de crédito o de débito.');
        }
        if ($e->param() === 'token') {
            return (string)__('Los datos de la tarjeta vencieron por seguridad. Vuelve a intentar.');
        }
        return (string)__('No pudimos procesar el pago. No se cobró. Vuelve a intentar o usa otro medio de pago.');
    }

    /** Motivo para los comentarios del pedido y el registro. */
    public function detail(array $payment): string
    {
        $error = (array)($payment['status_details']['error'] ?? []);
        $reason = (array)($error['reason'] ?? []);
        $parts = [
            $error['type'] ?? '',
            $reason['id'] ?? '',
            $reason['description'] ?? '',
            $reason['additional_description'] ?? '',
        ];
        $text = mb_substr(trim(strip_tags(implode(' ', array_filter($parts, 'is_scalar')))), 0, 300);
        if (($error['type'] ?? '') === 'cybersource_error') {
            $text .= '. ' . __('El comercio tiene Cybersource activo en Payway: revisa "No usar Cybersource" en los ajustes.');
        }
        return $text;
    }
}
