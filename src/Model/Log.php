<?php
declare(strict_types=1);

namespace Csfm\Payway\Model;

use Psr\Log\LoggerInterface;

/**
 * Registro en var/log/payway.log. Nunca recibe datos personales, de tarjeta ni claves.
 */
class Log
{
    private LoggerInterface $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    public function warning(string $reference, string $message): void
    {
        $this->logger->warning("Pago $reference: $message");
    }

    public function error(string $reference, string $message): void
    {
        $this->logger->error("Pago $reference: $message");
    }
}
