<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Ajustes del medio de pago. Cada vista de tienda puede tener su comercio de Payway.
 */
class Config
{
    public const CODE = 'csfm_payway';
    public const TEST = 'test';
    public const LIVE = 'live';

    public const CURRENCY = 'ARS';

    private ScopeConfigInterface $scopeConfig;
    private EncryptorInterface $encryptor;
    private Cards $cards;

    public function __construct(ScopeConfigInterface $scopeConfig, EncryptorInterface $encryptor, Cards $cards)
    {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->cards = $cards;
    }

    public function get(string $field, ?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue('payment/' . self::CODE . '/' . $field, ScopeInterface::SCOPE_STORE, $storeId);
        return is_scalar($value) ? trim((string)$value) : '';
    }

    public function isOn(string $field, ?int $storeId = null): bool
    {
        return $this->get($field, $storeId) === '1';
    }

    /** Ambiente. Sin un valor claro, pruebas. */
    public function mode(?int $storeId = null): string
    {
        return $this->get('environment', $storeId) === self::LIVE ? self::LIVE : self::TEST;
    }

    public function publicKey(string $mode, ?int $storeId = null): string
    {
        return $this->get('public_key_' . $mode, $storeId);
    }

    public function privateKey(string $mode, ?int $storeId = null): string
    {
        $value = $this->get('private_key_' . $mode, $storeId);
        // Lo guardado está cifrado como versión:cifrado:datos. Lo definido en env.php o el entorno puede no estarlo.
        return preg_match('/^\d+:\d+:/', $value) ? trim($this->encryptor->decrypt($value)) : $value;
    }

    public function hasKeys(?int $storeId = null): bool
    {
        $mode = $this->mode($storeId);
        return $this->publicKey($mode, $storeId) !== '' && $this->privateKey($mode, $storeId) !== '';
    }

    /** @return array[] Tarjetas activas con sus planes. Ver Cards::enabled(). */
    public function cards(?int $storeId = null): array
    {
        return $this->cards->enabled($this->get('cards', $storeId));
    }

    /** Tarjeta y plan elegidos, o null si no están disponibles. @return array|null name, network, count, code y rate */
    public function plan(int $methodId, int $code, ?int $storeId = null): ?array
    {
        $card = $this->cards($storeId)[$methodId] ?? null;
        $plan = $card['plans'][$code] ?? null;
        return $plan ? $plan + ['name' => $card['name'], 'network' => $card['network']] : null;
    }
}
