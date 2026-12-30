<?php
declare(strict_types=1);

namespace Csfm\Payway\Exception;

/**
 * Error de la API de Payway.
 */
class ApiException extends \Exception
{
    /** Parámetro que Payway rechazó, por ejemplo "bin". */
    private string $param;

    public function __construct(string $message, int $status = 0, string $param = '')
    {
        parent::__construct($message, $status);
        $this->param = $param;
    }

    /** No se sabe si Payway hizo la operación: hay que consultarla antes de repetirla. */
    public function isUncertain(): bool
    {
        $status = $this->getCode();
        return $status === 0 || $status === 408 || $status === 409 || $status >= 500;
    }

    public function param(): string
    {
        return $this->param;
    }
}
