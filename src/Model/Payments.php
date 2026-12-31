<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Csfm\Payway\Exception\ApiException;
use Csfm\Payway\Observer\ReturnCoupon;
use Magento\Framework\Event\ManagerInterface;
use Magento\Payment\Gateway\Command\CommandException;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;

/**
 * Ciclo del pago: cobrar, confirmar, capturar, anular y devolver.
 *
 * Los datos quedan en additional_information del pago. No incluyen titular ni documento.
 */
class Payments
{
    public const AUTHORIZED = 'authorized';
    public const CAPTURED = 'captured';
    public const VOIDED = 'voided';
    public const REJECTED = 'rejected';
    public const PENDING = 'pending';

    /** Avisa que Payway confirmó los datos de la tarjeta. Lo usa el módulo de ClearSale. */
    public const EVENT_CARD = 'csfm_payway_card_verified';

    /** Payway permite capturar hasta 15 días corridos después de autorizar. */
    public const CAPTURE_DAYS = 15;

    /** Tiempo sin encontrar un pago antes de darlo por no realizado. */
    private const NOT_FOUND_SECONDS = 1200;

    /**
     * Datos que solo escribe este módulo al cobrar. Otro medio de pago puede copiar en el carrito lo que
     * envía el navegador: se borran antes de comprar para que nadie presente un pago como ya hecho.
     */
    private const OWN_KEYS = [
        'state', 'payment_id', 'cents', 'refunded_cents', 'mode', 'reference', 'wants_capture', 'gave_up', 'authorized_at',
        'ticket', 'authorization', 'payment_method_id', 'card_name', 'installments',
        'bin', 'last_four_digits', 'cc_exp_month', 'cc_exp_year',
    ];

    private const STATES = [
        'approved' => self::CAPTURED,
        'accredited' => self::CAPTURED, // Aprobado y ya liquidado al comercio.
        'pre_approved' => self::AUTHORIZED,
        'rejected' => self::REJECTED,
        'annulled' => self::REJECTED,
        'refunded' => self::REJECTED,
    ];

    private Api $api;
    private Config $config;
    private CheckoutCard $card;
    private Attempts $attempts;
    private Fee $fee;
    private Messages $messages;
    private Log $log;
    private ManagerInterface $events;

    public function __construct(
        Api $api,
        Config $config,
        CheckoutCard $card,
        Attempts $attempts,
        Fee $fee,
        Messages $messages,
        Log $log,
        ManagerInterface $events
    ) {
        $this->api = $api;
        $this->config = $config;
        $this->card = $card;
        $this->attempts = $attempts;
        $this->fee = $fee;
        $this->messages = $messages;
        $this->log = $log;
        $this->events = $events;
    }

    /** Deja un pago como nuevo, sin datos de cobro que pudieron llegar desde el navegador. */
    public function clean(InfoInterface $payment): void
    {
        foreach (self::OWN_KEYS as $key) {
            $payment->unsAdditionalInformation($key);
        }
    }

    /** Autoriza sin cobrar. Si el comercio opera en un paso, Payway cobra igual y queda anotado. */
    public function authorize(Payment $payment, float $amount): void
    {
        $this->charge($payment, $amount, false);
        $payment->setIsTransactionClosed(false);
    }

    /** Cobra un pago nuevo o una autorización. */
    public function capture(Payment $payment, float $amount): void
    {
        $state = $payment->getAdditionalInformation('state');
        if ($state === null) {
            $this->charge($payment, $amount, true);
            return;
        }
        if (!in_array($state, [self::AUTHORIZED, self::CAPTURED], true)) {
            throw new CommandException(__('Este pago no tiene una autorización para cobrar.'));
        }
        $total = (int)$payment->getAdditionalInformation('cents');
        // Ya cobrado: también vale lo que falta facturar, si una parte se facturó antes sin cobro en línea.
        $isRest = $state === self::CAPTURED
            && $this->cents($amount) === $total - $this->cents((float)$payment->getOrder()->getBaseTotalInvoiced());
        if ($this->cents($amount) !== $total && !$isRest) {
            // Payway captura una sola vez: el resto quedaría sin cobrar.
            throw new CommandException(__('Payway cobra la autorización completa. Factura el pedido entero.'));
        }
        if ($state === self::CAPTURED) {
            return; // El comercio opera en un paso: el dinero ya se cobró al comprar.
        }
        try {
            $this->captureAuthorized($payment, $this->cents($amount));
        } catch (ApiException $e) {
            $this->log->error($this->reference($payment), 'captura. ' . $e->getMessage());
            throw new CommandException(__('Payway no pudo cobrar la autorización. %1', $e->getMessage()));
        }
    }

    /** Libera una autorización. Si Payway ya había cobrado, devuelve el dinero. */
    public function void(Payment $payment): void
    {
        $state = $payment->getAdditionalInformation('state');
        if (!in_array($state, [self::AUTHORIZED, self::CAPTURED], true)) {
            throw new CommandException(__('Este pago no tiene una autorización para anular.'));
        }
        if ($state === self::CAPTURED && (float)$payment->getOrder()->getBaseTotalInvoiced() > 0) {
            // Anular devuelve todo, también lo que ya se facturó.
            throw new CommandException(__('Payway ya cobró este pedido y una parte está facturada. Factura el resto y devuélvelo con una nota de crédito.'));
        }
        try {
            $this->reverse($payment);
        } catch (ApiException $e) {
            $this->log->error($this->reference($payment), 'anulación. ' . $e->getMessage());
            // Una autorización vencida ya no retiene dinero: no debe impedir que se cancele el pedido.
            if ($state !== self::AUTHORIZED || time() < $this->captureLimit($payment)) {
                throw new CommandException(__('Payway no pudo anular el pago. %1', $e->getMessage()));
            }
        }
        $payment->setAdditionalInformation('state', self::VOIDED);
        $payment->setIsTransactionClosed(true)->setShouldCloseParentTransaction(true);
    }

    /** Devuelve todo o una parte. */
    public function refund(Payment $payment, float $amount): void
    {
        if ($payment->getAdditionalInformation('state') !== self::CAPTURED) {
            throw new CommandException(__('Este pedido no tiene un cobro de Payway para devolver.'));
        }
        $cents = $this->cents($amount);
        $refunded = (int)$payment->getAdditionalInformation('refunded_cents');
        $left = (int)$payment->getAdditionalInformation('cents') - $refunded - $cents;
        if ($cents < 1 || $left < 0) {
            throw new CommandException(__('El importe a devolver no es válido.'));
        }
        // Se compara con Payway: una devolución anterior pudo hacerse sin que la tienda la guardara.
        $remaining = $this->remaining($payment);
        if ($remaining === null) {
            throw new CommandException(__('No se pudo consultar el pago en Payway. No se devolvió nada: vuelve a intentar.'));
        }
        if ($remaining === $left) {
            $payment->getOrder()->addCommentToStatusHistory((string)__(
                'Payway ya tenía hecha esta devolución: solo se registró, no se devolvió otra vez.'
            ));
        } elseif ($remaining === $left + $cents) {
            $this->sendRefund($payment, $left === 0 && $refunded === 0 ? null : $cents, $left);
        } else {
            throw new CommandException(__(
                'Lo devuelto en Payway no coincide con el pedido. Revisa el pago en el panel de Payway. No se devolvió nada.'
            ));
        }
        $payment->setAdditionalInformation('refunded_cents', $refunded + $cents);
        $payment->setIsTransactionClosed(true)->setShouldCloseParentTransaction($left === 0);
    }

    /** @throws CommandException */
    private function sendRefund(Payment $payment, ?int $cents, int $left): void
    {
        [$mode, $storeId, $id] = $this->identity($payment);
        try {
            $this->api->refund($mode, $storeId, $id, $cents);
        } catch (ApiException $e) {
            $this->log->error($this->reference($payment), 'devolución. ' . $e->getMessage());
            if (!$e->isUncertain()) {
                throw new CommandException(__('Payway no aceptó la devolución. %1', $e->getMessage()));
            }
            if ($this->remaining($payment) !== $left) {
                throw new CommandException(__(
                    'Payway no confirmó la devolución. Revisa el pago en el panel de Payway antes de repetirla.'
                ));
            }
        }
    }

    /** Averigua qué pasó con un pago sin confirmar. Magento actúa según las marcas que deja en el pago. */
    public function fetch(Payment $payment): void
    {
        if ($payment->getAdditionalInformation('state') !== self::PENDING) {
            return;
        }
        $reference = $this->reference($payment);
        $mode = (string)$payment->getAdditionalInformation('mode');
        $storeId = (int)$payment->getOrder()->getStoreId();
        try {
            $result = $this->api->find($mode, $storeId, $reference);
        } catch (ApiException $e) {
            $this->log->warning($reference, 'consulta fallida. ' . $e->getMessage());
            return;
        }
        if (!$result) {
            if (time() - $this->startedAt($payment) >= self::NOT_FOUND_SECONDS) {
                $this->deny($payment, (string)__('Payway: el pago no existe, no se cobró.'));
            }
            return;
        }
        $state = $this->state($result);
        if ($state === self::PENDING) {
            return;
        }
        if ($state === self::REJECTED) {
            $this->deny($payment, trim((string)__('Payway: pago no aprobado. %1', $this->messages->detail($result))));
            return;
        }
        $this->record($payment, $result, $state);
        if ($state === self::AUTHORIZED && $payment->getAdditionalInformation('wants_capture')) {
            try {
                $this->captureAuthorized($payment, (int)$payment->getAdditionalInformation('cents'));
            } catch (ApiException $e) {
                $this->log->error($reference, 'captura. ' . $e->getMessage());
                $payment->setAdditionalInformation('state', self::PENDING);
                if (!$e->isUncertain()) {
                    $this->giveBack($payment, $reference);
                }
                return;
            }
        }
        if ($state === self::CAPTURED && !$payment->getAdditionalInformation('wants_capture')) {
            $this->warnCaptured($payment);
        }
        $payment->setIsTransactionApproved(true);
    }

    /** Payway no quiso cobrar una autorización que llegó tarde: la libera y da la compra por no pagada. */
    private function giveBack(Payment $payment, string $reference): void
    {
        try {
            $this->reverse($payment);
        } catch (ApiException $e) {
            $this->log->error($reference, 'anulación. ' . $e->getMessage()); // Sigue pendiente: se repite.
            return;
        }
        $this->deny($payment, (string)__('Payway: autorizó el pago, pero no lo pudo cobrar. Se anuló y no se cobró.'));
    }

    private function warnCaptured(Payment $payment): void
    {
        $payment->getOrder()->addCommentToStatusHistory((string)__(
            'Payway ya cobró este pago porque el comercio opera en un paso. Crear la factura no vuelve a cobrar.'
        ));
    }

    /** Último día para cobrar una autorización. */
    public function captureLimit(Payment $payment): int
    {
        return (int)$payment->getAdditionalInformation('authorized_at') + self::CAPTURE_DAYS * 86400;
    }

    private function charge(Payment $payment, float $amount, bool $wantsCapture): void
    {
        $order = $payment->getOrder();
        $storeId = (int)$order->getStoreId();
        $quoteId = (int)$order->getQuoteId();
        $card = $this->card->take($quoteId);
        $methodId = (int)$payment->getAdditionalInformation('card');
        $plan = $this->config->plan($methodId, (int)$payment->getAdditionalInformation('plan'), $storeId);
        if (!$card || !$plan) {
            throw new CommandException(__('Faltan datos de la tarjeta. Complétalos y vuelve a intentar.'));
        }
        if ($order->getBaseCurrencyCode() !== Config::CURRENCY || $order->getOrderCurrencyCode() !== Config::CURRENCY) {
            throw new CommandException(__('Este medio de pago solo acepta pesos argentinos.'));
        }
        $fee = (float)$order->getData(Fee::BASE_FIELD);
        if (abs($this->fee->calculate($amount - $fee, $plan['rate']) - $fee) > 0.011) {
            throw new CommandException(__('El total cambió. Recarga la página y revisa las cuotas.'));
        }
        if (!$this->attempts->settle($quoteId)) {
            throw new CommandException(__(
                'Todavía estamos confirmando tu pago anterior. Espera unos minutos antes de volver a intentar.'
            ));
        }

        $mode = $this->config->mode($storeId);
        $reference = substr((string)$order->getIncrementId(), 0, 27) . '-' . bin2hex(random_bytes(4));
        foreach ([
            'reference' => $reference,
            'mode' => $mode,
            'cents' => $this->cents($amount),
            'payment_method_id' => $methodId,
            'card_name' => $plan['name'],
            // La cantidad real de cuotas: el código de Payway puede ser otro número.
            'installments' => $plan['count'],
            'bin' => $card['bin'],
            'last_four_digits' => $card['last_four_digits'],
            'cc_exp_month' => $card['cc_exp_month'],
            'cc_exp_year' => $card['cc_exp_year'],
        ] as $key => $value) {
            $payment->setAdditionalInformation($key, $value);
        }

        $this->attempts->open($reference, $quoteId, (string)$order->getIncrementId(), $storeId, $mode);
        $result = $this->pay($order, $mode, $storeId, $reference, $this->paymentRequest($payment, $card, $plan));
        $state = $result ? $this->state($result) : self::PENDING;
        if ($state === self::REJECTED) {
            $this->attempts->close($reference);
            $this->log->warning($reference, 'no aprobado. ' . $this->messages->detail($result));
            throw new CommandException(__($this->messages->forRejection($result)));
        }
        if ($state === self::AUTHORIZED && $wantsCapture) {
            // El comercio opera en dos pasos, pero la tienda está configurada para cobrar al comprar.
            $this->record($payment, $result, $state);
            $state = $this->captureNow($payment, $reference);
        }
        if ($state === self::PENDING) {
            // Magento deja el pedido en "Payment Review" y no lo da por pagado.
            $payment->setAdditionalInformation('state', self::PENDING);
            $payment->setAdditionalInformation('wants_capture', $wantsCapture);
            $payment->setTransactionId($reference)->setIsTransactionPending(true)->setIsTransactionClosed(false);
            $this->log->warning($reference, 'sin confirmar. Se consultará automáticamente.');
            return;
        }
        $this->record($payment, $result, $state);
        $payment->setTransactionId((string)$result['id']);
        $this->verifyCard($payment, $quoteId);
        if ($state === self::CAPTURED && !$wantsCapture) {
            $this->warnCaptured($payment);
        }
    }

    /** @return array|null Pago, o null si no se sabe si se hizo */
    private function pay(Order $order, string $mode, int $storeId, string $reference, array $request): ?array
    {
        try {
            return $this->api->pay($mode, $storeId, $request);
        } catch (ApiException $e) {
            $this->log->error($reference, $e->getMessage());
            if (!$e->isUncertain()) {
                $this->attempts->close($reference);
                throw new CommandException(__($this->messages->forError($e)));
            }
        }
        // La respuesta se perdió: el pago se busca, nunca se repite.
        foreach ([1, 3] as $seconds) {
            sleep($seconds);
            try {
                $payment = $this->api->find($mode, $storeId, $reference);
                if ($payment) {
                    return $payment;
                }
            } catch (ApiException $e) {
                continue;
            }
        }
        return null;
    }

    /**
     * Pedido de pago para la API.
     *
     * Con un plugin sobre Api::pay se puede completar, por ejemplo con los datos de Cybersource.
     */
    private function paymentRequest(Payment $payment, array $card, array $plan): array
    {
        $order = $payment->getOrder();
        $storeId = (int)$order->getStoreId();
        $customerId = $order->getCustomerId();
        $data = [
            'site_transaction_id' => $this->reference($payment),
            'token' => $card['token'],
            'payment_method_id' => (int)$payment->getAdditionalInformation('payment_method_id'),
            'bin' => $card['bin'],
            'amount' => (int)$payment->getAdditionalInformation('cents'),
            'currency' => Config::CURRENCY,
            'installments' => $plan['code'],
            'payment_type' => 'single',
            'sub_payments' => [],
            'description' => (string)__('Pedido %1', $order->getIncrementId()),
            'customer' => array_filter([
                'id' => $customerId ? (string)$customerId : 'guest-' . $order->getQuoteId(),
                'email' => (string)$order->getCustomerEmail(),
                'ip_address' => (string)$order->getRemoteIp(),
            ]),
        ];
        $name = $this->config->get('establishment_name', $storeId);
        if ($name !== '') {
            $data['establishment_name'] = mb_substr($name, 0, 25);
        }
        if ($this->config->isOn('skip_cybersource', $storeId)) {
            $data['fraud_detection'] = ['send_to_cs' => false];
        }
        return $data;
    }

    /** Captura inmediata de una compra. Si Payway no la acepta, la anula y rechaza la compra. */
    private function captureNow(Payment $payment, string $reference): string
    {
        try {
            $this->captureAuthorized($payment, (int)$payment->getAdditionalInformation('cents'));
            return self::CAPTURED;
        } catch (ApiException $e) {
            $this->log->error($reference, 'captura. ' . $e->getMessage());
        }
        if ($e->isUncertain()) {
            return self::PENDING;
        }
        try {
            $this->reverse($payment);
            $this->attempts->close($reference);
        } catch (ApiException $error) {
            // Queda anotado: la tarea programada lo anula.
            $this->log->error($reference, 'anulación. ' . $error->getMessage());
        }
        throw new CommandException(__('No pudimos procesar el pago. No se cobró. Vuelve a intentar o usa otro medio de pago.'));
    }

    /** @throws ApiException */
    private function captureAuthorized(Payment $payment, int $cents): void
    {
        [$mode, $storeId, $id] = $this->identity($payment);
        try {
            $result = $this->api->capture($mode, $storeId, $id, $cents);
        } catch (ApiException $e) {
            // Puede que un intento anterior haya cobrado sin que la tienda lo supiera.
            $result = $this->current($mode, $storeId, $id);
            if ($this->state($result) !== self::CAPTURED || (int)($result['amount'] ?? 0) !== $cents) {
                throw $e;
            }
        }
        if ($this->state($result) !== self::CAPTURED) {
            throw new ApiException($this->messages->detail($result), 402);
        }
        $payment->setAdditionalInformation('state', self::CAPTURED);
        $payment->setAdditionalInformation('cents', $cents);
    }

    /** @throws ApiException */
    private function reverse(Payment $payment): void
    {
        [$mode, $storeId, $id] = $this->identity($payment);
        try {
            $this->api->refund($mode, $storeId, $id);
        } catch (ApiException $e) {
            if (!in_array($this->current($mode, $storeId, $id)['status'] ?? '', ['annulled', 'refunded'], true)) {
                throw $e;
            }
        }
    }

    /** Centavos que quedan sin devolver en Payway, o null si no se sabe. */
    private function remaining(Payment $payment): ?int
    {
        $current = $this->current(...$this->identity($payment));
        $status = $current['status'] ?? '';
        if (in_array($status, ['annulled', 'refunded'], true)) {
            return 0; // Tras una devolución total, Payway deja el importe original.
        }
        return isset($current['amount']) ? (int)$current['amount'] : null;
    }

    /** Estado actual en Payway, o vacío si no responde. */
    private function current(string $mode, int $storeId, string $id): array
    {
        try {
            return $this->api->get($mode, $storeId, $id);
        } catch (ApiException $e) {
            return [];
        }
    }

    private function state(array $result): string
    {
        return self::STATES[$result['status'] ?? ''] ?? self::PENDING;
    }

    /** Anota el pago aprobado o autorizado. */
    private function record(Payment $payment, array $result, string $state): void
    {
        $details = (array)($result['status_details'] ?? []);
        $values = [
            'state' => $state,
            'payment_id' => (string)$result['id'],
            'ticket' => $this->plain($details['ticket'] ?? ''),
            'authorization' => $this->plain($details['card_authorization_code'] ?? ''),
            'authorized_at' => $this->startedAt($payment),
            'refunded_cents' => 0,
        ];
        foreach ($values as $key => $value) {
            $payment->setAdditionalInformation($key, $value);
        }
        if (isset($result['amount']) && (int)$result['amount'] !== (int)$payment->getAdditionalInformation('cents')) {
            $payment->getOrder()->addCommentToStatusHistory((string)__(
                'Payway: ATENCIÓN, el importe informado (%1) no coincide con el del pedido. Revisa el pago en el panel de Payway.',
                number_format((int)$result['amount'] / 100, 2, ',', '.')
            ));
        }
        $payment->setCcLast4($payment->getAdditionalInformation('last_four_digits'));
        $payment->setCcType($payment->getAdditionalInformation('card_name'));
        $payment->setTransactionAdditionalInfo(Transaction::RAW_DETAILS, array_filter([
            'payment_id' => $values['payment_id'],
            'reference' => $this->reference($payment),
            'status' => (string)$result['status'],
            'ticket' => $values['ticket'],
            'authorization' => $values['authorization'],
        ]));
    }

    /** El plazo corre desde la compra, aunque Payway la confirme días después. */
    private function startedAt(Payment $payment): int
    {
        $created = $payment->getOrder()->getCreatedAt(); // Vacío durante la compra. Está en UTC.
        return $created ? (int)strtotime($created . ' UTC') : time();
    }

    /** Reemplaza lo que informó el navegador por lo que registró Payway. */
    private function verifyCard(Payment $payment, int $quoteId): void
    {
        [$mode, $storeId, $id] = $this->identity($payment);
        try {
            $data = $this->api->get($mode, $storeId, $id, true)['card_data'] ?? null;
        } catch (ApiException $e) {
            $this->log->warning($this->reference($payment), 'no se confirmaron los datos de la tarjeta. ' . $e->getMessage());
            return;
        }
        if (!is_array($data)) {
            return;
        }
        if (preg_match('/^(\d{6})\D+(\d{4})$/D', (string)($data['card_number'] ?? ''), $match)) {
            $payment->setAdditionalInformation('bin', $match[1]);
            $payment->setAdditionalInformation('last_four_digits', $match[2]);
            $payment->setCcLast4($match[2]);
        }
        $holder = (array)($data['card_holder'] ?? []);
        if (!empty($holder['name'])) {
            $this->events->dispatch(self::EVENT_CARD, [
                'quote_id' => $quoteId,
                'card' => [
                    'card_holder_name' => (string)$holder['name'],
                    'card_holder_doc_number' => (string)($holder['identification']['number'] ?? ''),
                ],
            ]);
        }
    }

    private function deny(Payment $payment, string $comment): void
    {
        $payment->setAdditionalInformation('state', self::REJECTED);
        $payment->setIsTransactionDenied(true);
        $payment->getOrder()->setData(ReturnCoupon::FLAG, true);
        $payment->getOrder()->addCommentToStatusHistory($comment);
        $this->log->warning($this->reference($payment), $comment);
    }

    /** @return array Ambiente, tienda e ID del pago */
    private function identity(Payment $payment): array
    {
        return [
            (string)$payment->getAdditionalInformation('mode'),
            (int)$payment->getOrder()->getStoreId(),
            (string)$payment->getAdditionalInformation('payment_id'),
        ];
    }

    private function reference(Payment $payment): string
    {
        return (string)$payment->getAdditionalInformation('reference');
    }

    private function cents(float $amount): int
    {
        return (int)round($amount * 100);
    }

    /** @param mixed $value */
    private function plain($value): string
    {
        return is_scalar($value) ? mb_substr(strip_tags((string)$value), 0, 50) : '';
    }
}
