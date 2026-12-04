<?php
// Auxiliar de la prueba de concurrencia: intenta reservar un horario fijo y dice si pudo.
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
$db = Db::pdo();
$bot = new Bot(new Gemini('x', 'm', 'http://127.0.0.1:1'), $db);
$conv = $bot->crearConversacion()['id'];
$r = Agenda::instancia()->reservar($conv, 'kinesio', 'gimenez', $argv[1], $argv[2], 'Persona ' . chr(65 + (int) $argv[3]) . ' Prueba', '2615550' . (100 + (int) $argv[3]), 'particular');
echo isset($r['ok']) ? "ok\n" : "error\n";
