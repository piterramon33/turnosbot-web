<?php
declare(strict_types=1);

/**
 * Configuración: valores por defecto, pisados por config.local.php y después
 * por variables de entorno. Las claves de los modelos nunca van en el repositorio.
 */
final class Config
{
    private static ?array $valores = null;

    private const ENTORNO = [
        'BOT_PROVEEDOR'  => 'proveedor',
        'ANTHROPIC_API_KEY' => 'anthropic_api_key',
        'ANTHROPIC_MODELO'  => 'anthropic_modelo',
        'ANTHROPIC_URL'     => 'anthropic_url',
        'GEMINI_API_KEY' => 'gemini_api_key',
        'GEMINI_MODELO'  => 'gemini_modelo',
        'GEMINI_URL'     => 'gemini_url',
        'BOT_DB_DSN'     => 'db_dsn',
        'BOT_DIAG_TOKEN' => 'diag_token',
    ];

    public static function todo(): array
    {
        if (self::$valores !== null) {
            return self::$valores;
        }
        $defecto = [
            'proveedor'           => 'gemini',   // gemini | anthropic
            'anthropic_api_key'   => '',
            'anthropic_modelo'    => 'claude-haiku-5-5',
            'anthropic_url'       => 'https://api.anthropic.com',
            'gemini_api_key'      => '',
            'gemini_modelo'       => 'gemini-3.6-flash',
            'gemini_url'          => 'https://generativelanguage.googleapis.com/v1beta',
            'gemini_pensamiento'  => 'low',   // minimal | low | medium | high; '' = no enviar thinkingConfig
            'gemini_ipv4'         => false,   // true = conectar solo por IPv4
            'db_dsn'              => 'sqlite:' . BOT_RAIZ . '/data/bot.sqlite',
            'db_usuario'          => '',
            'db_clave'            => '',
            'zona_horaria'        => 'America/Argentina/Mendoza',
            'diag_token'          => '',
            'panel_clave'         => '',
            'limite_conversacion_hora' => 40,   // mensajes por conversación por hora
            'limite_global_dia'        => 600,  // mensajes por día entre todas
            'max_caracteres'           => 800,
        ];
        $archivo = BOT_RAIZ . '/config.local.php';
        $local = is_file($archivo) ? (require $archivo) : [];
        $valores = array_merge($defecto, is_array($local) ? $local : []);
        foreach (self::ENTORNO as $variable => $clave) {
            $v = getenv($variable);
            if ($v !== false && $v !== '') {
                $valores[$clave] = $v;
            }
        }
        return self::$valores = $valores;
    }

    public static function get(string $clave, mixed $defecto = null): mixed
    {
        return self::todo()[$clave] ?? $defecto;
    }
}
