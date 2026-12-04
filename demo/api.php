<?php
// API del chat. Acciones: iniciar, historial, mensaje.
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

// Una respuesta puede necesitar varias llamadas al modelo: se le da tiempo y se
// termina de guardar aunque la persona cierre la pestaña.
set_time_limit(150);
ignore_user_abort(true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function salir(array $datos, int $http = 200): never
{
    http_response_code($http);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function contarMensajes(PDO $db, string $desde, ?int $convId = null): int
{
    $sql = "SELECT COUNT(*) FROM mensajes WHERE rol = 'user' AND creado >= ?";
    $params = [$desde];
    if ($convId !== null) {
        $sql .= ' AND conversacion_id = ?';
        $params[] = $convId;
    }
    $s = $db->prepare($sql);
    $s->execute($params);
    return (int) $s->fetchColumn();
}

try {
    $accion = (string) ($_GET['a'] ?? '');
    $entrada = json_decode((string) file_get_contents('php://input'), true);
    $entrada = is_array($entrada) ? $entrada : [];
    $esPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $db = Db::pdo();
    $bot = new Bot(Modelo::desdeConfig(), $db);

    if ($accion === 'iniciar' && $esPost) {
        $conv = $bot->crearConversacion('web');
        salir(['token' => $conv['token'], 'estado' => 'bot', 'mensajes' => $bot->mensajesVisibles($conv['id'])]);
    }

    $conv = $bot->conversacion((string) ($entrada['token'] ?? $_GET['token'] ?? ''));
    if ($conv === null) {
        salir(['error' => 'Conversación no encontrada.'], 404);
    }

    if ($accion === 'historial') {
        $desde = max(0, (int) ($_GET['desde'] ?? 0));
        salir(['estado' => $conv['estado'], 'mensajes' => $bot->mensajesVisibles($conv['id'], $desde)]);
    }

    if ($accion === 'mensaje' && $esPost) {
        $texto = trim((string) ($entrada['texto'] ?? ''));
        $max = (int) Config::get('max_caracteres');
        if ($texto === '') {
            salir(['error' => 'El mensaje está vacío.'], 422);
        }
        if (mb_strlen($texto) > $max) {
            salir(['error' => "El mensaje es muy largo (máximo $max caracteres)."], 422);
        }
        if (contarMensajes($db, date('Y-m-d H:i:s', time() - 3600), $conv['id']) >= (int) Config::get('limite_conversacion_hora')) {
            salir(['respuesta' => 'Llegaste al máximo de mensajes por hora de esta demo. Probá más tarde.', 'limite' => true]);
        }
        if (contarMensajes($db, date('Y-m-d 00:00:00')) >= (int) Config::get('limite_global_dia')) {
            salir(['respuesta' => 'La demo llegó a su límite de mensajes de hoy. Volvé a probar mañana.', 'limite' => true]);
        }
        if ($conv['estado'] === 'humano') {
            // La conversación la tiene recepción: se guarda el mensaje y el bot no responde.
            $bot->anotar($conv['id'], $texto);
            salir(['respuesta' => null, 'estado' => 'humano']);
        }
        $respuesta = $bot->responder($conv['id'], $texto);
        $estado = $bot->conversacion($conv['token'])['estado'] ?? 'bot';
        salir(['respuesta' => $respuesta, 'estado' => $estado]);
    }

    salir(['error' => 'Acción no válida.'], 400);
} catch (Throwable $e) {
    error_log('[turnos-bot] ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    salir(['error' => 'Error interno. Probá de nuevo en un momento.'], 500);
}
