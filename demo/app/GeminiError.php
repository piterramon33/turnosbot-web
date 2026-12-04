<?php
declare(strict_types=1);

/**
 * Error al hablar con el modelo (Gemini o Claude; el nombre quedó de la primera versión). $tipo: config | cuota | red | api | vacio.
 */
final class GeminiError extends RuntimeException
{
    public function __construct(public readonly string $tipo, string $mensaje, public readonly int $http = 0)
    {
        parent::__construct($mensaje);
    }
}
