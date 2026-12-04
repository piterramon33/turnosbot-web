<?php
// Chat web. Versión mínima de la parte 1; el diseño definitivo llega en la parte 3.
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
$centro = Prompt::centro();
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h($centro['nombre']) ?> · Turnos</title>
<style>
  body { margin: 0; font: 16px/1.4 system-ui, sans-serif; background: #eef1f4; display: flex; flex-direction: column; height: 100dvh; }
  header { background: #12645a; color: #fff; padding: .8rem 1rem; }
  header small { opacity: .85; display: block; }
  header button { float: right; background: none; border: 1px solid rgba(255,255,255,.6); padding: .3rem .7rem; font-size: .85rem; }
  #chat { flex: 1; overflow-y: auto; padding: 1rem; display: flex; flex-direction: column; gap: .5rem; }
  .m { max-width: 80%; padding: .55rem .8rem; border-radius: 14px; white-space: pre-wrap; overflow-wrap: anywhere; background: #fff; align-self: flex-start; }
  .m.paciente { background: #d6f3ea; align-self: flex-end; }
  .m.aviso { align-self: center; background: none; color: #5a6675; font-size: .85rem; }
  form { display: flex; gap: .5rem; padding: .7rem; background: #fff; }
  input { flex: 1; padding: .7rem; border: 1px solid #c8d0d9; border-radius: 999px; font: inherit; }
  button { border: 0; border-radius: 999px; padding: 0 1.1rem; background: #12645a; color: #fff; font: inherit; }
  button:disabled { opacity: .5; }
</style>
</head>
<body>
<header><button type="button" id="nueva">Nueva conversación</button><?= $h($centro['nombre']) ?><small>Asistente de turnos<?= !empty($centro['es_demo']) ? ' · demo con datos ficticios' : '' ?></small></header>
<main id="chat" aria-live="polite"></main>
<form id="f" autocomplete="off">
  <input id="t" maxlength="<?= (int) Config::get('max_caracteres') ?>" placeholder="Escribí tu mensaje" aria-label="Mensaje" required>
  <button id="b">Enviar</button>
</form>
<script>
const chat = document.getElementById('chat'), f = document.getElementById('f'), t = document.getElementById('t'), b = document.getElementById('b');
const CLAVE = 'turnos_token';
let token = null;
try { token = localStorage.getItem(CLAVE); } catch (e) {}

function pintar(de, texto) {
  const d = document.createElement('div');
  d.className = 'm ' + de;
  d.textContent = texto;
  chat.appendChild(d);
  chat.scrollTop = chat.scrollHeight;
  return d;
}
async function pedir(accion, cuerpo) {
  const r = await fetch('api.php?a=' + accion, cuerpo
    ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(cuerpo) }
    : undefined);
  return { ok: r.ok, estado: r.status, datos: await r.json().catch(() => ({})) };
}
async function iniciar() {
  let r = token ? await pedir('historial&token=' + encodeURIComponent(token)) : null;
  if (!r || !r.ok) {
    r = await pedir('iniciar', {});
    token = r.datos.token || null;
    try { localStorage.setItem(CLAVE, token); } catch (e) {}
  }
  (r.datos.mensajes || []).forEach(m => pintar(m.de, m.texto));
}
f.addEventListener('submit', async (e) => {
  e.preventDefault();
  const texto = t.value.trim();
  if (!texto || !token) return;
  t.value = '';
  b.disabled = true;
  pintar('paciente', texto);
  const espera = pintar('aviso', 'Escribiendo…');
  try {
    const r = await pedir('mensaje', { token, texto });
    espera.remove();
    if (r.datos.respuesta) pintar('bot', r.datos.respuesta);
    else if (r.datos.estado === 'humano') pintar('aviso', 'Tu mensaje quedó para recepción.');
    else pintar('aviso', r.datos.error || 'No se pudo enviar. Probá de nuevo.');
  } catch (err) {
    espera.remove();
    pintar('aviso', 'Sin conexión. Probá de nuevo.');
  }
  b.disabled = false;
  t.focus();
});
document.getElementById('nueva').addEventListener('click', () => {
  try { localStorage.removeItem(CLAVE); } catch (e) {}
  location.reload();
});
iniciar().catch(() => pintar('aviso', 'No se pudo iniciar el chat.'));
</script>
</body>
</html>
