<?php
declare(strict_types=1);

/** Regla de agenda que no se cumple. $extra viaja al modelo junto con el mensaje. */
final class AgendaError extends DomainException
{
    public function __construct(string $mensaje, public readonly array $extra = [])
    {
        parent::__construct($mensaje);
    }
}
