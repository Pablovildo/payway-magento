<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Oculta el medio de pago si falta configurarlo, si la moneda no es ARS o si producción no usa HTTPS.
 */
class IsAvailable implements ObserverInterface
{
    private Config $config;
    private StoreManagerInterface $stores;

    public function __construct(Config $config, StoreManagerInterface $stores)
    {
        $this->config = $config;
        $this->stores = $stores;
    }

    public function execute(Observer $observer): void
    {
        $quote = $observer->getData('quote');
        $result = $observer->getData('result');
        if ($observer->getData('method_instance')->getCode() !== Config::CODE || !$result->getData('is_available')) {
            return;
        }
        $storeId = $quote instanceof Quote ? (int)$quote->getStoreId() : (int)$this->stores->getStore()->getId();
        $isReady = $this->config->hasKeys($storeId) && $this->config->cards($storeId);
        if ($isReady && $quote instanceof Quote) {
            $isReady = $quote->getBaseCurrencyCode() === Config::CURRENCY && $quote->getQuoteCurrencyCode() === Config::CURRENCY;
        }
        if ($isReady && $this->config->mode($storeId) === Config::LIVE) {
            $url = (string)$this->stores->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
            $isReady = strncmp($url, 'https://', 8) === 0;
        }
        $result->setData('is_available', (bool)$isReady);
    }
}
