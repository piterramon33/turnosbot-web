<?php
// Recibe el formulario de contacto: lo guarda fuera de public_html y avisa por mail.
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

const DESTINO = 'pedromramon03@gmail.com';
const REMITENTE = 'no-reply@turnosbot.com';

function responder(int $codigo, array $datos): never
{
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

// Campo trampa: si viene completo, es un robot. Respondemos ok y no guardamos nada.
if (trim((string) ($_POST['web'] ?? '')) !== '') {
    responder(200, ['ok' => true]);
}

$limpiar = static function (string $clave, int $max): string {
    $v = trim((string) ($_POST[$clave] ?? ''));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
};

$d = [
    'fecha'    => (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Mendoza')))->format('Y-m-d H:i'),
    'nombre'   => $limpiar('nombre', 80),
    'centro'   => $limpiar('centro', 120),
    'telefono' => $limpiar('telefono', 40),
    'email'    => $limpiar('email', 120),
    'rubro'    => $limpiar('rubro', 60),
    'plan'     => $limpiar('plan', 40),
    'mensaje'  => $limpiar('mensaje', 1500),
];

if ($d['nombre'] === '' || $d['telefono'] === '') {
    responder(422, ['ok' => false, 'error' => 'Completá tu nombre y un teléfono, así te podemos contactar.']);
}
if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
    responder(422, ['ok' => false, 'error' => 'El email no parece válido.']);
}

// Carpeta privada, fuera de public_html.
$dir = dirname(__DIR__) . '/privado';
if (!is_dir($dir)) {
    @mkdir($dir, 0700, true);
}

// Límite simple: 5 envíos por IP por hora.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'sin-ip';
$archivoLimite = $dir . '/limite_' . hash('sha256', $ip) . '.txt';
$ahora = time();
$marcas = is_file($archivoLimite) ? array_filter(array_map('intval', file($archivoLimite) ?: []), static fn ($t) => $t > $ahora - 3600) : [];
if (count($marcas) >= 5) {
    responder(429, ['ok' => false, 'error' => 'Recibimos varios mensajes seguidos. Escribinos por WhatsApp.']);
}
$marcas[] = $ahora;
@file_put_contents($archivoLimite, implode("\n", $marcas));

// Guardar en CSV (las fórmulas se neutralizan para que no se ejecuten al abrirlo en Excel).
$csv = $dir . '/contactos.csv';
$nuevo = !is_file($csv);
$fh = @fopen($csv, 'ab');
if ($fh) {
    if ($nuevo) {
        fputcsv($fh, array_keys($d));
    }
    fputcsv($fh, array_map(static fn ($v) => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, array_values($d)));
    fclose($fh);
}

// Aviso por mail.
$asunto = 'Nuevo contacto TurnosBot: ' . ($d['centro'] !== '' ? $d['centro'] : $d['nombre']);
$cuerpo = "Llegó un contacto desde turnosbot.com\n\n";
foreach ($d as $k => $v) {
    $cuerpo .= ucfirst($k) . ': ' . ($v !== '' ? $v : '-') . "\n";
}
$wa = preg_replace('/\D+/', '', $d['telefono']);
if ($wa !== '') {
    $cuerpo .= "\nResponder por WhatsApp: https://wa.me/" . $wa . "\n";
}
$cabeceras = [
    'From: TurnosBot <' . REMITENTE . '>',
    'Content-Type: text/plain; charset=UTF-8',
];
if ($d['email'] !== '') {
    $cabeceras[] = 'Reply-To: ' . str_replace(["\r", "\n"], '', $d['email']);
}
$enviado = @mail(DESTINO, '=?UTF-8?B?' . base64_encode($asunto) . '?=', $cuerpo, implode("\r\n", $cabeceras), '-f' . REMITENTE);

if (!$fh && !$enviado) {
    responder(500, ['ok' => false, 'error' => 'No se pudo enviar. Escribinos por WhatsApp.']);
}
responder(200, ['ok' => true]);
