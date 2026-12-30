<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Csfm\Payway\Exception\ApiException;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\OrderFactory;

/**
 * Cobros en curso.
 *
 * Magento cobra antes de guardar el pedido. Cada cobro se anota primero en una tabla: si el pedido
 * no llega a existir, el pago se busca por su referencia y se devuelve.
 */
class Attempts
{
    private const TABLE = 'csfm_payway_attempt';

    /** Tiempo que un cobro puede tardar en aparecer en Payway. */
    private const SETTLE_SECONDS = 120;

    /** Desde cuándo la tarea programada revisa un cobro: ninguna compra dura tanto. */
    private const REVIEW_SECONDS = 600;

    private ResourceConnection $resource;
    private OrderFactory $orderFactory;
    private Api $api;
    private Log $log;

    public function __construct(ResourceConnection $resource, OrderFactory $orderFactory, Api $api, Log $log)
    {
        $this->resource = $resource;
        $this->orderFactory = $orderFactory;
        $this->api = $api;
        $this->log = $log;
    }

    public function open(string $reference, int $quoteId, string $incrementId, int $storeId, string $mode): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), [
            'reference' => $reference,
            'quote_id' => $quoteId,
            'increment_id' => $incrementId,
            'store_id' => $storeId,
            'mode' => $mode,
            'created' => time(),
        ]);
    }

    public function close(string $reference): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['reference = ?' => $reference]
        );
    }

    /**
     * Resuelve los cobros anteriores de un carrito.
     *
     * @return bool false si todavía no se conoce el resultado de alguno: no se puede cobrar de nuevo
     */
    public function settle(int $quoteId): bool
    {
        $isSettled = true;
        foreach ($this->rows(['quote_id = ?' => $quoteId]) as $row) {
            $isSettled = $this->resolve($row, self::SETTLE_SECONDS) && $isSettled;
        }
        return $isSettled;
    }

    /** Revisa los cobros viejos que nadie cerró. */
    public function review(): void
    {
        foreach ($this->rows(['created < ?' => time() - self::REVIEW_SECONDS]) as $row) {
            $this->resolve($row, self::REVIEW_SECONDS);
        }
    }

    /** @return bool Si el cobro quedó resuelto */
    private function resolve(array $row, int $wait): bool
    {
        $reference = (string)$row['reference'];
        try {
            if (!$this->hasOrder($row)) {
                $payment = $this->api->find((string)$row['mode'], (int)$row['store_id'], $reference);
                if (!$payment && time() - (int)$row['created'] < $wait) {
                    return false;
                }
                if ($payment && in_array($payment['status'] ?? '', ['approved', 'accredited', 'pre_approved'], true)) {
                    $this->api->refund((string)$row['mode'], (int)$row['store_id'], (string)$payment['id']);
                    $this->log->warning($reference, 'se devolvió porque la compra no terminó y no hay pedido.');
                } elseif ($payment && !in_array($payment['status'] ?? '', ['rejected', 'annulled', 'refunded'], true)) {
                    return false; // Payway todavía no decidió.
                }
            }
            $this->close($reference);
            return true;
        } catch (ApiException $e) {
            $this->log->error($reference, 'cobro sin pedido, se revisa de nuevo. ' . $e->getMessage());
            return false;
        }
    }

    private function hasOrder(array $row): bool
    {
        $order = $this->orderFactory->create()
            ->loadByIncrementIdAndStoreId((string)$row['increment_id'], (int)$row['store_id']);
        $payment = $order->getId() ? $order->getPayment() : null;
        return $payment && $payment->getAdditionalInformation('reference') === $row['reference'];
    }

    private function rows(array $where): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::TABLE))->limit(100);
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }
        return $connection->fetchAll($select);
    }
}
