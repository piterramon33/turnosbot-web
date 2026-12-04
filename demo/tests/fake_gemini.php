<?php
// Gemini de mentira para las pruebas: php -S 127.0.0.1:8765 tests/fake_gemini.php
// Valida lo mismo que la API real valida en llamadas a funciones (roles,
// firmas de pensamiento, orden de respuestas) y contesta según una palabra
// clave del último mensaje del usuario.
declare(strict_types=1);

function responder(array $cuerpo, int $http = 200): never
{
    http_response_code($http);
    header('Content-Type: application/json');
    echo json_encode($cuerpo);
    exit;
}
function fallar(int $http, string $mensaje): never
{
    responder(['error' => ['code' => $http, 'message' => $mensaje, 'status' => 'ERROR']], $http);
}
function modelo(array $partes): never
{
    responder([
        'candidates' => [['content' => ['role' => 'model', 'parts' => $partes], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20, 'totalTokenCount' => 120],
    ]);
}
function llamada(string $nombre, array|stdClass $args, ?string $firma): array
{
    $parte = ['functionCall' => ['name' => $nombre, 'args' => $args]];
    if ($firma !== null) {
        $parte['thoughtSignature'] = $firma;
    }
    return $parte;
}

$ruta = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$crudo = (string) file_get_contents('php://input');
if (($_SERVER['HTTP_X_GOOG_API_KEY'] ?? '') !== 'clave-de-prueba') {
    fallar(403, 'API key not valid.');
}
if (str_ends_with($ruta, '/models')) {
    responder(['models' => [
        ['name' => 'models/gemini-3.6-flash', 'supportedGenerationMethods' => ['generateContent']],
        ['name' => 'models/embedding-x', 'supportedGenerationMethods' => ['embedContent']],
    ]]);
}
if (!preg_match('#/models/([^:/]+):generateContent$#', $ruta, $m)) {
    fallar(404, 'Not found.');
}
$req = json_decode($crudo);
file_put_contents(sys_get_temp_dir() . '/fake_gemini_ultimo.json', $crudo);

if ($m[1] === 'modelo-sin-pensamiento' && isset($req->generationConfig->thinkingConfig)) {
    fallar(400, 'Invalid JSON payload: thinking_config is not supported by this model.');
}
if (str_contains($crudo, '"args":[]') || str_contains($crudo, '"response":[]')) {
    fallar(400, 'Invalid value: args/response must be an object.');
}

// --- Validación de estructura -------------------------------------------
$contenidos = $req->contents ?? [];
if ($contenidos === [] || $contenidos[0]->role !== 'user') {
    fallar(400, 'The first content must have role user.');
}
$inicioTurno = 0;
foreach ($contenidos as $i => $c) {
    if ($i > 0 && $c->role === $contenidos[$i - 1]->role) {
        fallar(400, 'Roles must alternate between user and model.');
    }
    if ($c->role === 'user' && isset($c->parts[0]->text)) {
        $inicioTurno = $i;
    }
}
$pasos = 0;
foreach ($contenidos as $i => $c) {
    $llamadas = array_values(array_filter($c->parts ?? [], static fn ($p) => isset($p->functionCall)));
    if ($c->role !== 'model' || $llamadas === []) {
        continue;
    }
    if ($i > $inicioTurno) {
        $pasos++;
        if (!isset($llamadas[0]->thoughtSignature)) {
            fallar(400, "Function call in the $i. content block is missing a thought_signature.");
        }
    }
    $siguiente = $contenidos[$i + 1] ?? null;
    $respuestas = array_values(array_filter($siguiente->parts ?? [], static fn ($p) => isset($p->functionResponse)));
    if ($siguiente === null || $siguiente->role !== 'user' || count($respuestas) !== count($llamadas)) {
        fallar(400, 'Each function call must be followed by its function response.');
    }
    foreach ($llamadas as $k => $ll) {
        if ($ll->functionCall->name !== $respuestas[$k]->functionResponse->name) {
            fallar(400, 'Function responses are out of order.');
        }
    }
}

// --- Guion según el mensaje del usuario ------------------------------------
$texto = '';
foreach ($contenidos[$inicioTurno]->parts as $p) {
    $texto .= ($p->text ?? '') . ' ';
}
$ultimo = $contenidos[count($contenidos) - 1];
$resultados = json_encode(array_map(static fn ($p) => $p->functionResponse->response ?? null, $ultimo->parts ?? []));
$tiene = static fn (string $clave): bool => str_contains($texto, $clave);

if ($tiene('CUOTA')) {
    fallar(429, 'Resource has been exhausted (e.g. check quota).');
}
if ($tiene('BLOQUEO')) {
    responder(['promptFeedback' => ['blockReason' => 'SAFETY']]);
}
if ($tiene('ROTO400')) {
    fallar(400, 'Invalid request.');
}
if ($tiene('HISTMAL') && count($contenidos) > 1) {
    fallar(400, 'Invalid history.');
}
if ($tiene('BUCLE')) {
    modelo([llamada('eco', ['n' => $pasos], "firma-$pasos")]);
}
if ($tiene('PENSAMIENTO')) {
    modelo([['text' => 'razonamiento interno', 'thought' => true], ['text' => 'respuesta visible']]);
}
if ($tiene('RESERVA')) {
    // Guion de punta a punta: consulta disponibilidad y reserva el primer horario que recibe.
    if ($pasos === 0) {
        modelo([llamada('ver_disponibilidad', ['servicio_id' => 'kinesio'], 'firma-R0')]);
    }
    if ($pasos === 1) {
        $d = $ultimo->parts[0]->functionResponse->response->dias[0];
        modelo([llamada('reservar_turno', [
            'servicio_id' => 'kinesio', 'profesional_id' => $d->profesional_id, 'fecha' => $d->fecha, 'hora' => $d->horas[0],
            'paciente_nombre' => 'Ana Pérez', 'paciente_telefono' => '261 555-0101', 'cobertura' => 'OSDE',
        ], 'firma-R1')]);
    }
}
if ($pasos === 0) {
    if ($tiene('UNA')) {
        modelo([llamada('derivar_a_recepcion', ['motivo' => 'prueba de derivación'], 'firma-A')]);
    }
    if ($tiene('PARALELO')) {
        modelo([llamada('eco', ['n' => 1], 'firma-P'), llamada('eco', ['n' => 2], null)]);
    }
    if ($tiene('VACIO')) {
        modelo([llamada('sin_args', new stdClass(), 'firma-V')]);
    }
    if ($tiene('DOSPASOS')) {
        modelo([llamada('eco', ['n' => 1], 'firma-1')]);
    }
    if ($tiene('herramienta sumar')) {
        modelo([llamada('sumar', ['a' => 17, 'b' => 25], 'firma-S')]);
    }
    if ($tiene('INEXISTENTE')) {
        modelo([llamada('no_existe', ['x' => 1], 'firma-X')]);
    }
    modelo([['text' => 'ECO: ' . trim($texto)]]);
}
if ($pasos === 1 && $tiene('DOSPASOS')) {
    modelo([llamada('eco', ['n' => 2], 'firma-2')]);
}
modelo([['text' => 'LISTO ' . $resultados, 'thoughtSignature' => 'firma-final']]);
