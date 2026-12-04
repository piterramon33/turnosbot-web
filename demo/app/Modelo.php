<?php
declare(strict_types=1);

/** Elige el cliente del modelo según la configuración: 'proveedor' => 'gemini' | 'anthropic'. */
final class Modelo
{
    public static function proveedor(): string
    {
        return Config::get('proveedor') === 'anthropic' ? 'anthropic' : 'gemini';
    }

    public static function desdeConfig(): Gemini|Claude
    {
        return self::proveedor() === 'anthropic' ? Claude::desdeConfig() : Gemini::desdeConfig();
    }
}
