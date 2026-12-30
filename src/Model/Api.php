<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Csfm\Payway\Exception\ApiException;
use Magento\Framework\HTTP\Client\CurlFactory;

/**
 * Cliente de la API REST de Payway.
 *
 * Cada operación recibe el ambiente: un pago se consulta y se devuelve donde se cobró,
 * aunque los ajustes hayan cambiado.
 */
class Api
{
    public const URLS = [
        Config::TEST => 'https://developers.decidir.com/api/v2',
        Config::LIVE => 'https://ventasonline.payway.com.ar/api/v2',
    ];

    /** Payway documenta demoras de hasta 30 segundos. */
    private const TIMEOUT = 35;
    private const QUERY_TIMEOUT = 10;

    private CurlFactory $curlFactory;
    private Config $config;
    private Messages $messages;

    public function __construct(CurlFactory $curlFactory, Config $config, Messages $messages)
    {
        $this->messages = $messages;
        $this->curlFactory = $curlFactory;
        $this->config = $config;
    }

    /** Crea un pago. Un rechazo también es una respuesta válida. @throws ApiException */
    public function pay(string $mode, int $storeId, array $data): array
    {
        return $this->request('POST', '/payments', $mode, $storeId, $data);
    }

    /** Busca un pago por la referencia de la tienda. @throws ApiException */
    public function find(string $mode, int $storeId, string $reference): ?array
    {
        $list = $this->request('GET', '/payments?siteOperationId=' . rawurlencode($reference), $mode, $storeId);
        foreach ((array)($list['results'] ?? []) as $payment) {
            if (($payment['site_transaction_id'] ?? '') === $reference) {
                return $payment;
            }
        }
        return null;
    }

    /** @throws ApiException */
    public function get(string $mode, int $storeId, string $id, bool $withCard = false): array
    {
        return $this->request('GET', '/payments/' . rawurlencode($id) . ($withCard ? '?expand=card_data' : ''), $mode, $storeId);
    }

    /** @throws ApiException */
    public function capture(string $mode, int $storeId, string $id, int $cents): array
    {
        return $this->request('PUT', '/payments/' . rawurlencode($id), $mode, $storeId, ['amount' => $cents]);
    }

    /**
     * Sin importe, anula o devuelve todo.
     *
     * @throws ApiException Si Payway no la aprueba: también responde con un detalle cuando la rechaza.
     */
    public function refund(string $mode, int $storeId, string $id, ?int $cents = null): array
    {
        $data = $cents === null ? [] : ['amount' => $cents];
        $result = $this->request('POST', '/payments/' . rawurlencode($id) . '/refunds', $mode, $storeId, $data);
        $status = is_string($result['status'] ?? null) ? strip_tags($result['status']) : '';
        if ($status !== 'approved') {
            throw new ApiException(
                trim((string)__('Payway no aprobó la operación (%1). %2', $status, $this->messages->detail($result))),
                $status === 'rejected' ? 402 : 0
            );
        }
        return $result;
    }

    /** Comprueba las dos claves. @throws ApiException */
    public function check(string $mode, int $storeId): void
    {
        $this->request('GET', '/payments?pageSize=1', $mode, $storeId);
        $this->request('GET', '/payment-methods/1', $mode, $storeId, null, $this->config->publicKey($mode, $storeId));
    }

    private function request(
        string $method,
        string $path,
        string $mode,
        int $storeId,
        ?array $body = null,
        ?string $key = null
    ): array {
        $curl = $this->curlFactory->create();
        $curl->setTimeout($method === 'GET' ? self::QUERY_TIMEOUT : self::TIMEOUT);
        // Evita diferencias en cómo Magento interpreta las cabeceras HTTP/2.
        $curl->setOption(CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        $curl->setHeaders([
            'apikey' => $key ?? $this->config->privateKey($mode, $storeId),
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-cache',
        ]);
        try {
            $url = self::URLS[$mode] . $path;
            if ($method === 'GET') {
                $curl->get($url);
            } else {
                $curl->setOption(CURLOPT_CUSTOMREQUEST, $method);
                $curl->post($url, json_encode((object)$body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            }
        } catch (\Exception $e) {
            throw new ApiException($e->getMessage());
        }

        $status = (int)$curl->getStatus();
        $data = json_decode((string)$curl->getBody(), true);
        // Un pago rechazado llega con código 402 y el detalle completo.
        $isPayment = is_array($data) && isset($data['id'], $data['status']);
        if (is_array($data) && ($status === 200 || $status === 201 || ($status === 402 && $isPayment))) {
            return $data;
        }
        if ($status < 400) {
            throw new ApiException((string)__('Payway envió una respuesta ilegible.'));
        }
        $errors = [];
        foreach ((array)($data['validation_errors'] ?? []) as $error) {
            // Solo el código y el parámetro: el mensaje puede repetir datos del cliente.
            $errors[] = is_array($error)
                ? implode(': ', array_filter([$error['code'] ?? '', $error['param'] ?? ''], 'is_string'))
                : '';
        }
        $param = $data['validation_errors'][0]['param'] ?? '';
        throw new ApiException(
            trim((string)__('Payway respondió %1. %2', $status, implode(', ', array_filter($errors)))),
            $status,
            is_string($param) ? $param : ''
        );
    }
}
