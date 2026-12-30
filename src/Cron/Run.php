<?php
declare(strict_types=1);

namespace Csfm\Payway\Cron;

use Csfm\Payway\Model\Attempts;
use Csfm\Payway\Model\Orders;

/**
 * Cada cinco minutos: confirma pagos pendientes y devuelve cobros sin pedido.
 */
class Run
{
    private Orders $orders;
    private Attempts $attempts;

    public function __construct(Orders $orders, Attempts $attempts)
    {
        $this->orders = $orders;
        $this->attempts = $attempts;
    }

    public function execute(): void
    {
        $this->orders->confirmPending();
        $this->attempts->review();
    }
}
