<?php
// Pruebas de la parte 1: php tests/prueba_parte1.php
// Levanta un Gemini de mentira y ejercita el bucle del bot y la API del chat.
declare(strict_types=1);

$raiz = dirname(__DIR__);
$dbArchivo = sys_get_temp_dir() . '/turnos_prueba_' . getmypid() . '.sqlite';
putenv('GEMINI_URL=http://127.0.0.1:8765/v1beta');
putenv('GEMINI_API_KEY=clave-de-prueba');
putenv('GEMINI_MODELO=gemini-3.6-flash');
putenv('BOT_DB_DSN=sqlite:' . $dbArchivo);

function levantar(array $comando, int $puerto): mixed
{
    $proceso = proc_open($comando, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubos);
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $puerto, $e, $m, 0.1);
        if ($s) {
            fclose($s);
            return $proceso;
        }
        usleep(100_000);
    }
    fwrite(STDERR, "No arrancó el servidor en el puerto $puerto\n");
    exit(2);
}

$fake = levantar(['php', '-S', '127.0.0.1:8765', __DIR__ . '/fake_gemini.php'], 8765);
$app = levantar(['php', '-S', '127.0.0.1:8766', '-t', $raiz], 8766);
register_shutdown_function(static function () use ($fake, $app, $dbArchivo): void {
    proc_terminate($fake);
    proc_terminate($app);
    foreach (glob($dbArchivo . '*') as $f) {
        @unlink($f);
    }
});

require $raiz . '/app/bootstrap.php';

Herramientas::registrar('eco', 'Devuelve el número recibido.', ['n' => ['type' => 'integer']], ['n'],
    static fn (array $a): array => ['n' => $a['n'] ?? null]);
Herramientas::registrar('sin_args', 'No recibe nada.', [], [], static fn (): array => []);

$ok = 0;
$mal = 0;
function comprobar(string $nombre, bool $condicion, string $detalle = ''): void
{
    global $ok, $mal;
    $condicion ? $ok++ : $mal++;
    echo ($condicion ? '  ok   ' : '  FALLA ') . $nombre . ($condicion || $detalle === '' ? '' : "  → $detalle") . "\n";
}
function ultimoPedido(): stdClass
{
    return json_decode((string) file_get_contents(sys_get_temp_dir() . '/fake_gemini_ultimo.json'));
}
function http(string $metodo, string $ruta, ?array $cuerpo = null): array
{
    $ch = curl_init('http://127.0.0.1:8766' . $ruta);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    if ($cuerpo !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($cuerpo));
    }
    $r = (string) curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$codigo, json_decode($r, true) ?? [], $r];
}

$db = Db::pdo();
$bot = new Bot(Gemini::desdeConfig(), $db);
$nueva = static fn (): int => $bot->crearConversacion()['id'];
$estado = static fn (int $id): string => (string) $db->query("SELECT estado FROM conversaciones WHERE id = $id")->fetchColumn();
$roles = static fn (int $id): string => implode(',', $db->query("SELECT rol FROM mensajes WHERE conversacion_id = $id ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

echo "Bucle del bot\n";
$c = $nueva();
$r = $bot->responder($c, 'hola');
comprobar('respuesta de texto simple', $r === 'ECO: hola', $r);
comprobar('envía instrucciones de sistema y herramientas', isset(ultimoPedido()->systemInstruction->parts[0]->text)
    && in_array('derivar_a_recepcion', array_column(ultimoPedido()->tools[0]->functionDeclarations, 'name'), true));
comprobar('el saludo no viaja al modelo', count(ultimoPedido()->contents) === 1);

$r = $bot->responder($c, 'segundo mensaje');
comprobar('conserva el historial entre mensajes', count(ultimoPedido()->contents) === 3 && $r === 'ECO: segundo mensaje', $r);

$c = $nueva();
$r = $bot->responder($c, 'UNA persona por favor');
comprobar('una llamada a función con firma devuelta', str_starts_with($r, 'LISTO') && str_contains($r, '"ok":true'), $r);
comprobar('la herramienta se ejecutó (estado humano)', $estado($c) === 'humano');
comprobar('la firma viaja en la parte original', (ultimoPedido()->contents[1]->parts[0]->thoughtSignature ?? '') === 'firma-A');
comprobar('guarda user, model, tool, model', $roles($c) === 'saludo,user,model,tool,model', $roles($c));

$c = $nueva();
$r = $bot->responder($c, 'PARALELO');
comprobar('llamadas en paralelo: respuestas juntas y en orden', $r === 'LISTO [{"n":1},{"n":2}]', $r);

$c = $nueva();
$r = $bot->responder($c, 'VACIO');
comprobar('args y response vacíos viajan como {}', $r === 'LISTO [{}]', $r);

$c = $nueva();
$r = $bot->responder($c, 'DOSPASOS');
comprobar('dos pasos seguidos con sus firmas', $r === 'LISTO [{"n":2}]', $r);
$r = $bot->responder($c, 'y ahora texto');
comprobar('el turno siguiente acepta el historial con funciones', $r === 'ECO: y ahora texto', $r);

$c = $nueva();
$r = $bot->responder($c, 'INEXISTENTE');
comprobar('herramienta inexistente devuelve error al modelo', str_contains($r, 'no existe'), $r);

$c = $nueva();
$r = $bot->responder($c, 'BUCLE');
comprobar('tope de pasos corta un bucle', $r === Bot::MSG_SIN_SALIDA, $r);
$r = $bot->responder($c, 'después del bucle');
comprobar('después del tope la conversación sigue', $r === 'ECO: después del bucle', $r);

$c = $nueva();
$r = $bot->responder($c, 'CUOTA');
comprobar('cuota agotada: mensaje amable', $r === Bot::MSG_CUOTA, $r);
$r = $bot->responder($c, 'sigo');
comprobar('después de un error los roles siguen alternando', $r === 'ECO: sigo', $r);

$c = $nueva();
comprobar('respuesta bloqueada: mensaje de error', $bot->responder($c, 'BLOQUEO') === Bot::MSG_ERROR);
comprobar('filtra las partes de pensamiento', $bot->responder($c, 'PENSAMIENTO') === 'respuesta visible');

$c = $nueva();
$bot->responder($c, 'uno');
$r = $bot->responder($c, 'HISTMAL');
comprobar('historial rechazado: corta y reintenta', $r === 'ECO: HISTMAL', $r);
comprobar('400 persistente: mensaje de error', $bot->responder($nueva(), 'ROTO400') === Bot::MSG_ERROR);

$c = $nueva();
$bot->anotar($c, 'primero');
$r = $bot->responder($c, 'segundo');
comprobar('dos mensajes seguidos del usuario se unen', $r === 'ECO: primero segundo', $r);

$c = $nueva();
for ($i = 0; $i < 25; $i++) {
    $bot->responder($c, "m$i");
}
$h = $bot->historial($c);
comprobar('el historial se recorta y empieza en usuario', count($h) <= 40 && $h[0]->role === 'user' && isset($h[0]->parts[0]->text), (string) count($h));

echo "Cliente de Gemini\n";
$g = new Gemini('clave-de-prueba', 'modelo-sin-pensamiento', 'http://127.0.0.1:8765/v1beta', 'low');
$r = $g->generar('', [['role' => 'user', 'parts' => [['text' => 'hola']]]]);
comprobar('si rechaza thinkingConfig, reintenta sin él', Gemini::texto($r['content']) === 'ECO: hola' && $g->aviso !== null);
comprobar('lista solo modelos de generateContent', $g->listarModelos() === ['gemini-3.6-flash']);
try {
    (new Gemini('otra', 'x', 'http://127.0.0.1:8765/v1beta'))->generar('', [['role' => 'user', 'parts' => [['text' => 'a']]]]);
    comprobar('clave inválida lanza error', false);
} catch (GeminiError $e) {
    comprobar('clave inválida lanza error', $e->http === 403 && $e->tipo === 'api');
}
try {
    (new Gemini('', 'x', 'http://127.0.0.1:1'))->generar('', []);
    comprobar('sin clave lanza error de configuración', false);
} catch (GeminiError $e) {
    comprobar('sin clave lanza error de configuración', $e->tipo === 'config');
}
try {
    (new Gemini('k', 'x', 'http://127.0.0.1:1'))->generar('', [['role' => 'user', 'parts' => [['text' => 'a']]]]);
    comprobar('servidor caído lanza error de red', false);
} catch (GeminiError $e) {
    comprobar('servidor caído lanza error de red', $e->tipo === 'red');
}

echo "API del chat\n";
[$cod, $j] = http('POST', '/api.php?a=iniciar');
$token = $j['token'] ?? '';
comprobar('iniciar devuelve token y saludo', $cod === 200 && strlen($token) === 32 && ($j['mensajes'][0]['de'] ?? '') === 'bot');
[$cod, $j] = http('POST', '/api.php?a=mensaje', ['token' => $token, 'texto' => 'hola api']);
comprobar('mensaje devuelve la respuesta', $cod === 200 && $j['respuesta'] === 'ECO: hola api' && $j['estado'] === 'bot', json_encode($j));
[$cod, $j] = http('GET', '/api.php?a=historial&token=' . $token);
comprobar('historial trae saludo, paciente y bot', $cod === 200 && array_column($j['mensajes'], 'de') === ['bot', 'paciente', 'bot']);
[$cod] = http('POST', '/api.php?a=mensaje', ['token' => $token, 'texto' => '   ']);
comprobar('mensaje vacío: 422', $cod === 422);
[$cod] = http('POST', '/api.php?a=mensaje', ['token' => $token, 'texto' => str_repeat('a', 801)]);
comprobar('mensaje demasiado largo: 422', $cod === 422);
[$cod] = http('POST', '/api.php?a=mensaje', ['token' => str_repeat('0', 32), 'texto' => 'x']);
comprobar('token desconocido: 404', $cod === 404);
[$cod] = http('POST', '/api.php?a=mensaje', ['token' => "' OR 1=1 --", 'texto' => 'x']);
comprobar('token con formato inválido: 404', $cod === 404);
[$cod] = http('GET', '/api.php?a=mensaje&token=' . $token);
comprobar('mensaje por GET no se acepta', $cod === 400);
[$cod, $j] = http('POST', '/api.php?a=mensaje', ['token' => $token, 'texto' => 'UNA persona']);
comprobar('la derivación cambia el estado en la respuesta', $j['estado'] === 'humano', json_encode($j));
[$cod, $j] = http('POST', '/api.php?a=mensaje', ['token' => $token, 'texto' => 'sigo acá']);
comprobar('con recepción a cargo el bot no responde', $cod === 200 && $j['respuesta'] === null && $j['estado'] === 'humano');
[$cod, , $crudo] = http('POST', '/api.php?a=mensaje', ['token' => $token, 'texto' => '<script>alert(1)</script>']);
comprobar('la API responde JSON, no HTML', $cod === 200 && json_decode($crudo) !== null);

echo "\n$ok correctas, $mal fallidas\n";
exit($mal === 0 ? 0 : 1);
