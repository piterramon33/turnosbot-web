<?php
// Diagnóstico de instalación. Abrir como diagnostico.php?t=EL_TOKEN
// Hace llamadas reales al modelo configurado (Gemini o Claude); no muestra nunca la clave.
// Con &medir=1 devuelve en JSON el tiempo de un pedido (lo usa la tabla de velocidad).
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

const PRUEBA = [['role' => 'user', 'parts' => [['text' => 'Respondé solo con la palabra: funciona']]]];
const NIVELES = ['', 'minimal', 'low', 'medium', 'high'];

$pasos = [];
$velocidad = [];
function paso(string $estado, string $titulo, string $detalle = ''): void
{
    global $pasos;
    $pasos[] = [$estado, $titulo, $detalle];
}
function consejo(GeminiError $e): string
{
    if (Modelo::proveedor() === 'anthropic') {
        return match (true) {
            stripos($e->getMessage(), 'credit') !== false => 'Se terminaron los créditos de la cuenta o el workspace llegó a su límite de gasto. Revisalo en platform.claude.com → Billing / Limits.',
            $e->tipo === 'cuota' => 'Claude está saturado o se llegó al límite de pedidos por minuto. Probá de nuevo en un momento.',
            $e->tipo === 'red' => 'El servidor no pudo salir a internet hacia api.anthropic.com. Probá de nuevo; si sigue, consultá a Hostinger.',
            $e->http === 401 => 'La clave no es válida: revisá que esté bien copiada, sin espacios, y que no la hayas desactivado en la Console.',
            $e->http === 404 => 'Ese modelo no existe para esta clave. Elegí uno de la lista y ponelo en anthropic_modelo.',
            default => '',
        };
    }
    return match (true) {
        $e->tipo === 'cuota' => 'La clave funciona, pero se agotó el cupo del nivel gratuito. Mirá los límites del proyecto en AI Studio.',
        $e->tipo === 'red' => 'El servidor no pudo salir a internet hacia Google. Probá de nuevo; si sigue, consultá a Hostinger.',
        $e->http === 404 => 'Ese modelo no existe para esta clave. Elegí uno de la lista y ponelo en gemini_modelo.',
        $e->http === 400 || $e->http === 403 => 'Revisá que la clave esté bien copiada, sin espacios.',
        default => '',
    };
}

$token = (string) Config::get('diag_token');
$autorizado = $token !== '' && hash_equals($token, (string) ($_GET['t'] ?? ''));

if ($autorizado && isset($_GET['medir'])) {
    // Un pedido mínimo con el modelo y el nivel de pensamiento indicados.
    header('Content-Type: application/json; charset=utf-8');
    $modelo = (string) ($_GET['m'] ?? '');
    $nivel = (string) ($_GET['p'] ?? '');
    if (!preg_match('/^[a-z0-9.\-]{3,60}$/', $modelo) || !in_array($nivel, NIVELES, true)) {
        echo json_encode(['error' => 'Parámetros inválidos.']);
        exit;
    }
    $g = Modelo::proveedor() === 'anthropic'
        ? new Claude((string) Config::get('anthropic_api_key'), $modelo, rtrim((string) Config::get('anthropic_url'), '/'))
        : new Gemini((string) Config::get('gemini_api_key'), $modelo, rtrim((string) Config::get('gemini_url'), '/'), $nivel, ($_GET['v4'] ?? '') === '1');
    try {
        $r = $g->generar('', PRUEBA);
        echo json_encode([
            'ms' => $r['ms'],
            'tiempos' => $g->tiempos,
            'reintentos' => $g->reintentos,
            'tokens' => (int) ($r['uso']['totalTokenCount'] ?? 0),
            'pensados' => (int) ($r['uso']['thoughtsTokenCount'] ?? 0),
            'aviso' => $g->aviso,
        ]);
    } catch (GeminiError $e) {
        echo json_encode(['error' => $e->getMessage(), 'http' => $e->http, 'tiempos' => $g->tiempos]);
    }
    exit;
}

if ($token === '') {
    http_response_code(503);
    paso('mal', 'Falta configurar el acceso', 'Copiá config.local.example.php como config.local.php, completá la clave del modelo y diag_token, y abrí diagnostico.php?t=TU_TOKEN.');
} elseif (!$autorizado) {
    http_response_code(403);
    paso('mal', 'Token incorrecto', 'Abrí diagnostico.php?t= seguido del valor de diag_token.');
} else {
    // 1. Entorno
    paso(PHP_VERSION_ID >= 80100 ? 'ok' : 'mal', 'PHP ' . PHP_VERSION, PHP_VERSION_ID >= 80100 ? '' : 'Hace falta PHP 8.1 o superior. Se cambia en hPanel → Avanzado → Configuración de PHP.');
    $driver = strtok((string) Config::get('db_dsn'), ':');
    $faltan = array_filter(['curl', 'mbstring', 'pdo', 'pdo_' . $driver], static fn (string $e): bool => !extension_loaded($e));
    paso($faltan === [] ? 'ok' : 'mal', 'Extensiones de PHP', $faltan === [] ? '' : 'Faltan: ' . implode(', ', $faltan));

    // 2. Base de datos
    try {
        Db::registrar(null, 'diagnostico', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
        paso('ok', 'Base de datos (' . $driver . ')', 'Conecta, crea tablas y escribe.');
    } catch (Throwable $e) {
        paso('mal', 'Base de datos (' . $driver . ')', $e->getMessage() . ($driver === 'sqlite' ? ' — la carpeta data/ tiene que tener permiso de escritura.' : ''));
    }

    // 3. Datos del centro
    try {
        $problemas = Agenda::problemasDeConfiguracion(Prompt::centro());
        paso($problemas === [] ? 'ok' : 'mal', 'Datos del centro (app/centro.json)', implode(' ', $problemas));
    } catch (Throwable $e) {
        paso('mal', 'Datos del centro (app/centro.json)', 'El archivo no es un JSON válido: ' . $e->getMessage());
    }

    // 4. Carpetas internas protegidas (.htaccess)
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host)) {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $base = ($https ? 'https://' : 'http://') . $host . rtrim(dirname((string) $_SERVER['SCRIPT_NAME']), '/\\');
        $ch = curl_init($base . '/app/centro.json');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 6]);
        curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($codigo === 200) {
            paso('mal', 'Carpetas internas expuestas', 'app/ se puede leer desde afuera, así que data/ también. Verificá que se haya subido el archivo .htaccess.');
        } elseif ($codigo === 0) {
            paso('aviso', 'Carpetas internas', 'No se pudo comprobar desde el servidor. Abrí a mano /app/centro.json: tiene que dar error 403.');
        } else {
            paso('ok', 'Carpetas internas protegidas', "app/ responde $codigo desde afuera.");
        }
    }

    // 5. Modelo (Gemini o Claude, según 'proveedor')
    $esClaude = Modelo::proveedor() === 'anthropic';
    $nombre = $esClaude ? 'Claude' : 'Gemini';
    $campoClave = $esClaude ? 'anthropic_api_key' : 'gemini_api_key';
    $gemini = Modelo::desdeConfig();
    $modelo = $gemini->modelo();
    $nivel = $esClaude ? '' : (string) Config::get('gemini_pensamiento');
    if ((string) Config::get($campoClave) === '') {
        paso('mal', "Clave de $nombre", "Falta $campoClave en config.local.php.");
    } else {
        paso('ok', "Clave de $nombre cargada", 'Modelo configurado: ' . $modelo . ($esClaude ? '' : ' · pensamiento: ' . ($nivel === '' ? 'sin indicar' : $nivel)));
        $modelos = [];
        try {
            $modelos = $gemini->listarModelos();
            $flash = array_values(array_filter($modelos, static fn (string $m): bool => ($esClaude ? str_contains($m, 'claude') : str_contains($m, 'flash'))
                && !preg_match('/image|tts|live|audio|embedding|transcribe/', $m)));
            in_array($modelo, $modelos, true)
                ? paso('ok', 'El modelo existe para esta clave', 'Modelos disponibles para la clave: ' . count($modelos) . '.')
                : paso('mal', 'El modelo configurado no aparece en la lista', 'Opciones: ' . implode(', ', array_slice($flash, 0, 10)));
        } catch (GeminiError $e) {
            paso('mal', 'Listado de modelos', $e->getMessage() . ' ' . consejo($e));
        }

        try {
            $r = $gemini->generar('', PRUEBA);
            $tokens = (int) ($r['uso']['totalTokenCount'] ?? 0);
            paso($r['ms'] > 8000 ? 'aviso' : 'ok', "$nombre responde", '"' . Gemini::texto($r['content']) . '" en ' . $r['ms'] . ' ms, ' . $tokens . ' tokens.'
                . ($r['ms'] > 8000 ? ' Es lento para un chat: medí la velocidad acá abajo y elegí la combinación más rápida.' : ''));
        } catch (GeminiError $e) {
            paso('mal', "$nombre no respondió", $e->getMessage() . ' ' . consejo($e));
        }

        // 6. Ida y vuelta de una llamada a función, que es lo que usa el bot.
        try {
            $sumar = [[
                'name' => 'sumar',
                'description' => 'Suma dos números enteros.',
                'parameters' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']], 'required' => ['a', 'b']],
            ]];
            $historial = [['role' => 'user', 'parts' => [['text' => '¿Cuánto es 17 + 25? Usá la herramienta sumar y decime el resultado.']]]];
            $r1 = $gemini->generar('', $historial, $sumar);
            $llamadas = Gemini::llamadas($r1['content']);
            if ($llamadas === [] || $llamadas[0]['nombre'] !== 'sumar') {
                paso('mal', 'Llamadas a funciones', 'El modelo no pidió la herramienta. Respondió: "' . Gemini::texto($r1['content']) . '"');
            } else {
                $firma = $esClaude ? '' : (str_contains((string) json_encode($r1['content']), 'thoughtSignature') ? ' con firma de pensamiento' : ' sin firma de pensamiento');
                $a = (int) ($llamadas[0]['args']['a'] ?? 0);
                $b = (int) ($llamadas[0]['args']['b'] ?? 0);
                $historial[] = $r1['content'];
                $historial[] = ['role' => 'user', 'parts' => [['functionResponse' => ['name' => 'sumar', 'response' => ['resultado' => $a + $b]]]]];
                $r2 = $gemini->generar('', $historial, $sumar);
                $final = Gemini::texto($r2['content']);
                paso(str_contains($final, (string) ($a + $b)) ? 'ok' : 'aviso', 'Llamadas a funciones, ida y vuelta',
                    "Pidió sumar($a, $b)$firma y respondió: \"$final\" (" . ($r1['ms'] + $r2['ms']) . ' ms en total).');
            }
        } catch (GeminiError $e) {
            paso('mal', 'Llamadas a funciones', $e->getMessage() . ' ' . consejo($e));
        }
        if ($gemini->aviso !== null) {
            paso('aviso', 'Nivel de pensamiento', $gemini->aviso);
        }

        // 7. Combinaciones para la tabla de velocidad.
        $velocidad = $esClaude ? [['m' => $modelo, 'p' => '', 'v4' => 0]] : [
            ['m' => $modelo, 'p' => $nivel, 'v4' => 0],
            ['m' => $modelo, 'p' => 'minimal', 'v4' => 0],
            ['m' => $modelo, 'p' => $nivel, 'v4' => 1],
        ];
        $candidatos = $esClaude ? ['claude-haiku-5-5', 'claude-sonnet-5-5'] : ['gemini-3.5-flash-lite', 'gemini-3.5-flash', 'gemini-3.1-flash-lite', 'gemini-3.8-flash'];
        $otros = array_diff(array_intersect($candidatos, $modelos), [$modelo]);
        foreach ($otros as $otro) {
            $velocidad[] = ['m' => $otro, 'p' => $esClaude ? '' : 'minimal', 'v4' => 0];
        }
        $velocidad = array_values(array_unique($velocidad, SORT_REGULAR));
    }
}

$malos = count(array_filter($pasos, static fn (array $p): bool => $p[0] === 'mal'));
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Diagnóstico del bot de turnos</title>
<style>
  body { font: 16px/1.5 system-ui, sans-serif; max-width: 760px; margin: 2rem auto; padding: 0 1rem; color: #1c2430; }
  h1 { font-size: 1.4rem; }
  h2 { font-size: 1.1rem; margin-top: 2rem; }
  ul { list-style: none; padding: 0; }
  li { border: 1px solid #d9dee5; border-radius: 10px; padding: .7rem .9rem; margin: .5rem 0; }
  li b::before { margin-right: .5rem; font-weight: 700; }
  .ok b::before { content: "✔"; color: #1a7f4b; }
  .mal { border-color: #d9534f; background: #fdf3f2; }
  .mal b::before { content: "✖"; color: #c0392b; }
  .aviso { border-color: #e0a800; background: #fffaf0; }
  .aviso b::before { content: "!"; color: #b07d00; }
  small { display: block; color: #4a5565; overflow-wrap: anywhere; }
  .resumen { font-weight: 600; }
  button { font: inherit; padding: .5rem 1rem; border-radius: 8px; border: 1px solid #12645a; background: #12645a; color: #fff; cursor: pointer; }
  button:disabled { opacity: .5; cursor: default; }
  .tabla { overflow-x: auto; }
  table { border-collapse: collapse; width: 100%; font-size: .9rem; margin-top: .8rem; }
  th, td { border-bottom: 1px solid #d9dee5; padding: .4rem .5rem; text-align: right; white-space: nowrap; }
  th:first-child, td:first-child, th:nth-child(2), td:nth-child(2) { text-align: left; }
</style>
</head>
<body>
<h1>Diagnóstico del bot de turnos</h1>
<p class="resumen"><?= $malos === 0 ? 'Todo en orden.' : "Hay $malos punto(s) para corregir." ?></p>
<ul>
<?php foreach ($pasos as [$estado, $titulo, $detalle]): ?>
  <li class="<?= $h($estado) ?>"><b><?= $h($titulo) ?></b><?php if ($detalle !== ''): ?><small><?= $h($detalle) ?></small><?php endif; ?></li>
<?php endforeach; ?>
</ul>
<?php if ($velocidad !== []): ?>
<h2>Velocidad</h2>
<p>Mide dos veces cada combinación de modelo y nivel de pensamiento con un pedido mínimo. Usa <?= count($velocidad) * 2 ?> pedidos del cupo. Para un chat conviene quedarse con la fila de menor tiempo total.</p>
<button id="medir">Medir velocidad</button>
<div class="tabla">
<table id="tabla" hidden>
  <thead><tr><th>Modelo</th><th>Pensamiento</th><th>Total (ms)</th><th>Conexión</th><th>Espera al modelo</th><th>Tokens</th><th>Nota</th></tr></thead>
  <tbody></tbody>
</table>
</div>
<script>
const combinaciones = <?= json_encode($velocidad, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const boton = document.getElementById('medir'), tabla = document.getElementById('tabla'), cuerpo = tabla.querySelector('tbody');
const token = new URLSearchParams(location.search).get('t') || '';
function fila(c, r) {
  const tr = document.createElement('tr');
  const notas = [];
  if (c.v4) notas.push('solo IPv4');
  if (r.reintentos) notas.push('reintentó ' + r.reintentos);
  if (r.aviso) notas.push('sin nivel de pensamiento');
  if (r.error) notas.push('error: ' + r.error);
  const t = r.tiempos || {};
  [c.m, c.p || 'sin indicar', r.ms ?? '—', t.conexion ?? '—', t.espera ?? '—',
   r.tokens ? r.tokens + (r.pensados ? ' (' + r.pensados + ' pensados)' : '') : '—', notas.join(' · ')]
    .forEach(v => { const td = document.createElement('td'); td.textContent = v; tr.appendChild(td); });
  cuerpo.appendChild(tr);
}
boton.addEventListener('click', async () => {
  boton.disabled = true;
  tabla.hidden = false;
  cuerpo.textContent = '';
  for (const c of combinaciones) {
    for (let i = 0; i < 2; i++) {
      boton.textContent = 'Midiendo ' + c.m + '…';
      const url = '?t=' + encodeURIComponent(token) + '&medir=1&m=' + encodeURIComponent(c.m) + '&p=' + encodeURIComponent(c.p) + '&v4=' + c.v4;
      const r = await fetch(url).then(x => x.json()).catch(() => ({ error: 'sin respuesta del servidor' }));
      fila(c, r);
    }
  }
  boton.textContent = 'Medir de nuevo';
  boton.disabled = false;
});
</script>
<?php endif; ?>
</body>
</html>
