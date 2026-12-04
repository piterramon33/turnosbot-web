<?php
// Punto de arranque común: carga de clases, configuración y zona horaria.
declare(strict_types=1);

define('BOT_RAIZ', dirname(__DIR__));

spl_autoload_register(static function (string $clase): void {
    $archivo = __DIR__ . '/' . $clase . '.php';
    if (is_file($archivo)) {
        require $archivo;
    }
});

date_default_timezone_set((string) Config::get('zona_horaria'));
Herramientas::cargarBase();
AgendaHerramientas::registrar();
