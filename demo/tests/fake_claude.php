<?php
// Claude de mentira para las pruebas: php -S 127.0.0.1:8767 tests/fake_claude.php
// Valida lo que la API real exige con herramientas (roles alternados, primer
// mensaje del usuario, cada tool_use respondido con su tool_result al principio
// del turno siguiente) y contesta según una palabra clave del usuario.
declare(strict_types=1);

function responder(array $cuerpo, int $http = 200): never
{
    http_response_code($http);
    header('Content-Type: application/json');
    echo json_encode($cuerpo);
    exit;
}
function fallar(int $http, string $mensaje, string $tipo = 'invalid_request_error'): never
{
    responder(['type' => 'error', 'error' => ['type' => $tipo, 'message' => $mensaje]], $http);
}
function mensaje(array $bloques, string $stop = 'end_turn'): never
{
    responder(['id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'content' => $bloques, 'stop_reason' => $stop,
        'usage' => ['input_tokens' => 90, 'output_tokens' => 20, 'cache_read_input_tokens' => 10]]);
}
function uso(string $id, string $nombre, array|stdClass $input): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => $nombre, 'input' => $input];
}

$ruta = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'clave-de-prueba') {
    fallar(401, 'invalid x-api-key', 'authentication_error');
}
if (($_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '') === '') {
    fallar(400, 'anthropic-version header is required');
}
if ($ruta === '/v1/models') {
    responder(['data' => [['id' => 'claude-haiku-5-5'], ['id' => 'claude-sonnet-5-5']]]);
}
if ($ruta !== '/v1/messages') {
    fallar(404, 'Not found', 'not_found_error');
}
$crudo = (string) file_get_contents('php://input');
file_put_contents(sys_get_temp_dir() . '/fake_claude_ultimo.json', $crudo);
$req = json_decode($crudo);

if (!in_array($req->model ?? '', ['claude-haiku-5-5', 'claude-sonnet-5-5'], true)) {
    fallar(404, 'model: ' . ($req->model ?? ''), 'not_found_error');
}
foreach ($req->tools ?? [] as $t) {
    if (!isset($t->input_schema->type) || !is_object($t->input_schema->properties ?? null)) {
        fallar(400, "tools: input_schema of {$t->name} must have type and an object of properties");
    }
}
if (str_contains($crudo, '"input":[]')) {
    fallar(400, 'tool_use.input must be an object');
}

// --- Validación de estructura -------------------------------------------
$msgs = $req->messages ?? [];
if ($msgs === [] || $msgs[0]->role !== 'user') {
    fallar(400, 'messages: first message must use the "user" role');
}
$pendientes = [];
foreach ($msgs as $i => $m) {
    if ($i > 0 && $m->role === $msgs[$i - 1]->role) {
        fallar(400, 'messages: roles must alternate between "user" and "assistant"');
    }
    $tipos = array_map(static fn ($b) => $b->type, $m->content);
    if ($m->role === 'user') {
        $resultados = [];
        foreach ($m->content as $k => $b) {
            if ($b->type === 'tool_result') {
                if ($k > 0 && $m->content[$k - 1]->type !== 'tool_result') {
                    fallar(400, 'tool_result blocks must come first');
                }
                $resultados[] = $b->tool_use_id;
            }
        }
        sort($resultados);
        $p = $pendientes;
        sort($p);
        if ($resultados !== $p) {
            fallar(400, 'messages.' . $i . ': tool_use ids were found without tool_result blocks immediately after: ' . implode(',', array_diff($p, $resultados)));
        }
        $pendientes = [];
    } else {
        if (in_array('tool_result', $tipos, true)) {
            fallar(400, 'assistant cannot send tool_result');
        }
        foreach ($m->content as $b) {
            if ($b->type === 'tool_use') {
                $pendientes[] = $b->id;
            }
        }
    }
}

// --- Guion ----------------------------------------------------------------
$ultimo = $msgs[count($msgs) - 1];
$inicio = 0;
foreach ($msgs as $i => $m) {
    if ($m->role === 'user' && in_array('text', array_map(static fn ($b) => $b->type, $m->content), true)) {
        $inicio = $i;
    }
}
$texto = '';
foreach ($msgs[$inicio]->content as $b) {
    $texto .= ($b->type === 'text' ? $b->text : '') . ' ';
}
$pasos = count(array_filter(array_slice($msgs, $inicio), static fn ($m) => $m->role === 'assistant'));
$tiene = static fn (string $c): bool => str_contains($texto, $c);
$resultados = array_map(static fn ($b) => json_decode((string) $b->content), array_values(array_filter($ultimo->content, static fn ($b) => $b->type === 'tool_result')));

if ($tiene('CUOTA')) {
    fallar(429, 'rate_limit_error', 'rate_limit_error');
}
if ($tiene('SINCREDITO')) {
    fallar(400, 'Your credit balance is too low to access the Anthropic API.');
}
if ($tiene('SOBRECARGA')) {
    $marca = sys_get_temp_dir() . '/fake_claude_sobrecarga';
    if (!is_file($marca)) {
        touch($marca);
        fallar(529, 'Overloaded', 'overloaded_error');
    }
    @unlink($marca);
    mensaje([['type' => 'text', 'text' => 'Recuperado']]);
}
if ($tiene('RESERVA')) {
    if ($pasos === 0) {
        mensaje([['type' => 'text', 'text' => 'Busco horarios.'], uso('toolu_R0', 'ver_disponibilidad', ['servicio_id' => 'kinesio'])], 'tool_use');
    }
    if ($pasos === 1) {
        $d = $resultados[0]->dias[0];
        mensaje([uso('toolu_R1', 'reservar_turno', [
            'servicio_id' => 'kinesio', 'profesional_id' => $d->profesional_id, 'fecha' => $d->fecha, 'hora' => $d->horas[0],
            'paciente_nombre' => 'Ana Pérez', 'paciente_telefono' => '261 555-0101', 'cobertura' => 'OSDE',
        ])], 'tool_use');
    }
}
if ($pasos === 0) {
    if ($tiene('PARALELO')) {
        mensaje([uso('toolu_P1', 'eco', ['n' => 1]), uso('toolu_P2', 'eco', ['n' => 2])], 'tool_use');
    }
    if ($tiene('VACIO')) {
        mensaje([uso('toolu_V', 'sin_args', new stdClass())], 'tool_use');
    }
    if ($tiene('herramienta sumar')) {
        mensaje([uso('toolu_S', 'sumar', ['a' => 17, 'b' => 25])], 'tool_use');
    }
    mensaje([['type' => 'text', 'text' => 'ECO: ' . trim($texto)]]);
}
mensaje([['type' => 'text', 'text' => 'LISTO ' . json_encode($resultados)]]);
