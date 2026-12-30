<?php
declare(strict_types=1);

namespace Csfm\Payway\Observer;

use Csfm\Payway\Exception\ApiException;
use Csfm\Payway\Model\Api;
use Csfm\Payway\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Comprueba las claves al guardar los ajustes de este medio de pago.
 */
class CheckConnection implements ObserverInterface
{
    private Config $config;
    private Api $api;
    private ManagerInterface $messages;
    private StoreManagerInterface $stores;

    public function __construct(Config $config, Api $api, ManagerInterface $messages, StoreManagerInterface $stores)
    {
        $this->config = $config;
        $this->api = $api;
        $this->messages = $messages;
        $this->stores = $stores;
    }

    public function execute(Observer $observer): void
    {
        $changed = implode(' ', (array)$observer->getData('changed_paths'));
        if (strpos($changed, '/' . Config::CODE . '/') === false) {
            return;
        }
        if ($observer->getData('store')) {
            $storeId = (int)$this->stores->getStore($observer->getData('store'))->getId();
        } elseif ($observer->getData('website')) {
            $storeId = (int)$this->stores->getWebsite($observer->getData('website'))->getDefaultStore()->getId();
        } else {
            $storeId = 0; // Ámbito general.
        }
        if (!$this->config->isOn('active', $storeId)) {
            return;
        }
        if (!$this->config->hasKeys($storeId)) {
            $this->messages->addWarningMessage(__('Payway: faltan las claves del ambiente elegido.'));
            return;
        }
        try {
            $this->api->check($this->config->mode($storeId), $storeId);
            $this->messages->addSuccessMessage(__('Payway: conexión correcta.'));
        } catch (ApiException $e) {
            $this->messages->addErrorMessage(__('Payway: revisa las claves. %1', $e->getMessage()));
        }
    }
}
