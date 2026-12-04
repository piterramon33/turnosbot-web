<?php
// Pruebas del adaptador de Claude: php tests/prueba_claude.php
// Levanta un Claude de mentira; no gasta créditos.
declare(strict_types=1);

$raiz = dirname(__DIR__);
$dbArchivo = sys_get_temp_dir() . '/turnos_claude_' . getmypid() . '.sqlite';
putenv('BOT_PROVEEDOR=anthropic');
putenv('ANTHROPIC_API_KEY=clave-de-prueba');
putenv('BOT_DB_DSN=sqlite:' . $dbArchivo);
require $raiz . '/app/bootstrap.php';

$fake = proc_open(['php', '-S', '127.0.0.1:8767', __DIR__ . '/fake_claude.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $t);
for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', 8767, $e, $m, 0.1)); $i++) {
    usleep(100_000);
}
register_shutdown_function(static function () use ($fake, $dbArchivo): void {
    proc_terminate($fake);
    foreach (glob($dbArchivo . '*') as $f) {
        @unlink($f);
    }
});

Herramientas::registrar('eco', 'Devuelve el número recibido.', ['n' => ['type' => 'integer']], ['n'],
    static fn (array $a): array => ['n' => $a['n'] ?? null]);
Herramientas::registrar('sin_args', 'No recibe nada.', [], [], static fn (): array => []);

$ok = 0;
$mal = 0;
function comprobar(string $nombre, bool $condicion, mixed $detalle = ''): void
{
    global $ok, $mal;
    $condicion ? $ok++ : $mal++;
    $extra = $condicion || $detalle === '' ? '' : '  → ' . (is_string($detalle) ? $detalle : json_encode($detalle, JSON_UNESCAPED_UNICODE));
    echo ($condicion ? '  ok   ' : '  FALLA ') . $nombre . $extra . "\n";
}
function ultimoPedido(): stdClass
{
    return json_decode((string) file_get_contents(sys_get_temp_dir() . '/fake_claude_ultimo.json'));
}

$db = Db::pdo();
$modelo = Modelo::desdeConfig();
$bot = new Bot($modelo, $db);
$conv = static fn (): int => $bot->crearConversacion()['id'];

echo "Configuración\n";
comprobar('con proveedor anthropic se usa Claude', $modelo instanceof Claude && $modelo->modelo() === 'claude-haiku-5-5');
$claude = new Claude('clave-de-prueba', 'claude-haiku-5-5', 'http://127.0.0.1:8767');
$bot = new Bot($claude, $db);
comprobar('lista los modelos', $claude->listarModelos() === ['claude-haiku-5-5', 'claude-sonnet-5-5']);

echo "Conversación\n";
$c1 = $conv();
$r = $bot->responder($c1, 'hola');
comprobar('responde texto', $r === 'ECO: hola', $r);
$p = ultimoPedido();
comprobar('manda sistema con caché y herramientas con input_schema', ($p->system[0]->cache_control->type ?? '') === 'ephemeral' && isset($p->tools[0]->input_schema));
$sinArgs = array_values(array_filter($p->tools, static fn ($t) => $t->name === 'sin_args'))[0] ?? null;
comprobar('herramienta sin parámetros: properties es un objeto', $sinArgs && is_object($sinArgs->input_schema->properties));
$r = $bot->responder($c1, 'otra vez');
comprobar('segundo mensaje con historial alternado', str_starts_with($r, 'ECO:') && count(ultimoPedido()->messages) === 3, $r);

$c2 = $conv();
$r = $bot->responder($c2, 'PARALELO');
comprobar('dos herramientas en paralelo, resultados en orden', $r === 'LISTO [{"n":1},{"n":2}]', $r);
$ids = array_map(static fn ($b) => $b->tool_use_id, ultimoPedido()->messages[2]->content);
comprobar('cada tool_result lleva el id de su tool_use', $ids === ['toolu_P1', 'toolu_P2'], $ids);
$r = $bot->responder($c2, 'seguimos');
comprobar('el historial con herramientas se reenvía bien', str_starts_with($r, 'ECO:'), $r);

$c3 = $conv();
$r = $bot->responder($c3, 'VACIO');
comprobar('herramienta con {} vuelve como objeto', str_starts_with($r, 'LISTO'), $r);

$c4 = $conv();
$r = $bot->responder($c4, 'RESERVA un turno de kinesio');
$fila = $db->query("SELECT p.nombre FROM turnos t JOIN pacientes p ON p.id = t.paciente_id WHERE t.conversacion_id = $c4")->fetch();
comprobar('de punta a punta: consulta, reserva y queda en la base', str_contains($r, '"ok":true') && $fila && $fila['nombre'] === 'Ana Pérez', $r);

echo "Errores\n";
$c5 = $conv();
comprobar('429 → mensaje de cuota', $bot->responder($c5, 'CUOTA') === Bot::MSG_CUOTA);
comprobar('sin crédito → mensaje de error', $bot->responder($conv(), 'SINCREDITO') === Bot::MSG_ERROR);
@unlink(sys_get_temp_dir() . '/fake_claude_sobrecarga');
$r = $bot->responder($conv(), 'SOBRECARGA');
comprobar('529 una vez → reintenta y responde', $r === 'Recuperado' && $claude->reintentos === 1, $r);
try {
    (new Claude('otra', 'claude-haiku-5-5', 'http://127.0.0.1:8767'))->generar('', [['role' => 'user', 'parts' => [['text' => 'a']]]]);
    comprobar('clave inválida da error', false);
} catch (GeminiError $e) {
    comprobar('clave inválida da error 401', $e->http === 401 && $e->tipo === 'api');
}

echo "Historial raro o de la época de Gemini\n";
$hist = [
    ['role' => 'model', 'parts' => [['text' => 'saludo suelto']]],
    ['role' => 'user', 'parts' => [['text' => 'hola']]],
    ['role' => 'model', 'parts' => [['text' => 'pensando', 'thought' => true], ['functionCall' => ['name' => 'eco', 'args' => ['n' => 1]], 'thoughtSignature' => 'x']]],
    ['role' => 'user', 'parts' => [['functionResponse' => ['name' => 'eco', 'response' => ['n' => 1]]]]],
    ['role' => 'model', 'parts' => [['functionCall' => ['name' => 'eco', 'args' => ['n' => 2]]]]],
    ['role' => 'user', 'parts' => [['text' => 'sigo']]],
    ['role' => 'user', 'parts' => [['text' => 'y sigo']]],
];
$m = Claude::mensajes($hist);
comprobar('arranca con el usuario, sin pensamientos', $m[0]['role'] === 'user' && !str_contains(json_encode($m), 'pensando'));
comprobar('llamadas sin id reciben uno y se emparejan', $m[1]['content'][0]['id'] === $m[2]['content'][0]['tool_use_id'], $m);
comprobar('llamada sin respuesta se cierra con un error antes del texto',
    $m[4]['content'][0]['type'] === 'tool_result' && $m[4]['content'][1]['text'] === 'sigo' && $m[4]['content'][2]['text'] === 'y sigo', $m[4]);
$r = $claude->generar('', $hist);
comprobar('la API de mentira acepta ese historial', Gemini::texto($r['content']) !== '');

echo "\n$ok correctas, $mal fallidas\n";
exit($mal === 0 ? 0 : 1);
