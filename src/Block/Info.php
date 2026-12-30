<?php
declare(strict_types=1);

namespace Csfm\Payway\Block;

use Csfm\Payway\Model\Config;
use Csfm\Payway\Model\Payments;
use Magento\Framework\App\Area;
use Magento\Framework\DataObject;
use Magento\Framework\View\Element\Template\Context;
use Magento\Payment\Block\Info as BaseInfo;

/**
 * Detalle del pago en el pedido. El cliente ve menos datos que el comercio.
 */
class Info extends BaseInfo
{
    private Payments $payments;

    public function __construct(Context $context, Payments $payments, array $data = [])
    {
        parent::__construct($context, $data);
        $this->payments = $payments;
    }

    /** Los correos y los PDF piden el modo seguro. Si nadie lo define, solo el panel muestra todo. */
    public function getIsSecureMode()
    {
        return $this->hasIsSecureMode()
            ? parent::getIsSecureMode()
            : $this->_appState->getAreaCode() !== Area::AREA_ADMINHTML;
    }

    protected function _prepareSpecificInformation($transport = null)
    {
        $transport = parent::_prepareSpecificInformation($transport);
        $payment = $this->getInfo();
        $info = (array)$payment->getAdditionalInformation();
        $rows = [];
        if (isset($info['last_four_digits'])) {
            $rows[(string)__('Tarjeta')] = ($info['card_name'] ?? '') . ' •••• ' . $info['last_four_digits'];
            $rows[(string)__('Cuotas')] = (string)($info['installments'] ?? '');
        }
        if (isset($info['reference']) && !$this->getIsSecureMode()) {
            $state = $info['state'] ?? '';
            $states = [
                Payments::AUTHORIZED => __('Autorizado, sin cobrar'),
                Payments::CAPTURED => __('Cobrado'),
                Payments::VOIDED => __('Anulado'),
                Payments::REJECTED => __('No aprobado'),
                Payments::PENDING => __('Sin confirmar: no lo cobres de nuevo'),
            ];
            $rows[(string)__('Estado en Payway')] = (string)($states[$state] ?? $state);
            if ($state === Payments::AUTHORIZED) {
                $rows[(string)__('Cobrar antes del')] = $this->formatDate(
                    date('Y-m-d H:i:s', $this->payments->captureLimit($payment)),
                    \IntlDateFormatter::MEDIUM
                );
            }
            $rows[(string)__('ID en Payway')] = (string)($info['payment_id'] ?? '');
            $rows[(string)__('Referencia')] = (string)$info['reference'];
            $rows[(string)__('BIN')] = (string)($info['bin'] ?? '');
            $rows[(string)__('Cupón')] = (string)($info['ticket'] ?? '');
            $rows[(string)__('Autorización')] = (string)($info['authorization'] ?? '');
            if (($info['mode'] ?? '') === Config::TEST) {
                $rows[(string)__('Ambiente')] = (string)__('Pruebas');
            }
        }
        return $transport->addData(array_filter($rows, 'strlen'));
    }
}
