<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Datos del formulario de tarjeta. Son públicos: solo incluyen la clave pública.
 */
class ConfigProvider implements ConfigProviderInterface
{
    private Config $config;
    private StoreManagerInterface $stores;
    private ResolverInterface $locale;

    public function __construct(Config $config, StoreManagerInterface $stores, ResolverInterface $locale)
    {
        $this->config = $config;
        $this->stores = $stores;
        $this->locale = $locale;
    }

    public function getConfig(): array
    {
        $storeId = (int)$this->stores->getStore()->getId();
        if (!$this->config->isOn('active', $storeId)) {
            return [];
        }
        $mode = $this->config->mode($storeId);
        $cards = [];
        foreach ($this->config->cards($storeId) as $id => $card) {
            $cards[] = ['id' => $id, 'name' => $card['name'], 'network' => $card['network'], 'plans' => array_values($card['plans'])];
        }
        return ['payment' => [Config::CODE => [
            'url' => Api::URLS[$mode] . '/tokens',
            'key' => $this->config->publicKey($mode, $storeId),
            'test' => $mode === Config::TEST,
            'cards' => $cards,
            'currency' => Config::CURRENCY,
            'locale' => str_replace('_', '-', $this->locale->getLocale()),
            'feeCode' => Fee::FIELD,
            'text' => $this->texts(),
        ]]];
    }

    private function texts(): array
    {
        return array_map('strval', [
            'number' => __('Número de la tarjeta'),
            'holder' => __('Nombre como figura en la tarjeta'),
            'expiry' => __('Vencimiento (MM/AA)'),
            'cvv' => __('Código de seguridad'),
            'document' => __('DNI del titular'),
            'card' => __('Tarjeta'),
            'plan' => __('Cuotas'),
            'choose' => __('Elige una opción'),
            'one' => __('1 pago de {amount}'),
            'many' => __('{count} cuotas de {amount} (total {total})'),
            'test' => __('Ambiente de pruebas: no se cobra dinero.'),
            'e_number' => __('Revisa el número de la tarjeta.'),
            'e_network' => __('No aceptamos esa tarjeta. Usa otra.'),
            'e_holder' => __('Escribe el nombre como figura en la tarjeta.'),
            'e_expiry' => __('Revisa el vencimiento de la tarjeta.'),
            'e_cvv' => __('Revisa el código de seguridad.'),
            'e_document' => __('Revisa el DNI del titular.'),
            'e_card' => __('Elige el tipo de tarjeta.'),
            'e_plan' => __('Elige la cantidad de cuotas.'),
            'e_total' => __('Actualizamos el total con tu plan de cuotas. Revísalo y confirma de nuevo.'),
            'e_data' => __('Payway no aceptó los datos de la tarjeta. Revísalos.'),
            'e_connect' => __('No pudimos conectar con Payway. No se cobró. Vuelve a intentar.'),
        ]);
    }
}
