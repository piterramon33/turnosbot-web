<?php
// Chat web del asistente de turnos.
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
$centro = Prompt::centro();
$esDemo = !empty($centro['es_demo']);
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$inicial = preg_match('/^\s*(\X)/u', (string) $centro['nombre'], $m) ? $m[1] : '·';   // primera letra (sin depender de mbstring)
header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#12645a">
<title><?= $h($centro['nombre']) ?> · Turnos</title>
<meta name="description" content="Sacá, cambiá o cancelá tu turno en <?= $h($centro['nombre']) ?> por chat, a cualquier hora.">
<?php if ($esDemo): ?>
<meta property="og:title" content="Demo de TurnosBot · Sacá un turno por chat">
<meta property="og:description" content="Probá el asistente como si fueras paciente: pedí, cambiá o cancelá un turno. Centro y datos ficticios.">
<meta property="og:url" content="https://turnosbot.com/demo/">
<meta property="og:type" content="website">
<meta property="og:image" content="https://turnosbot.com/og.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="TurnosBot: tus turnos se agendan solos, a toda hora">
<meta name="twitter:card" content="summary_large_image">
<?php endif; ?>
<style>
  :root { --verde: #12645a; --verde-osc: #0b4a42; --menta: #d6f3ea; --sol: #ffcf5c; --tinta: #18222d; --gris: #5a6675; --fondo: #eef1f4; --borde: #dbe1e7; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 16px/1.45 "Segoe UI", system-ui, -apple-system, sans-serif; color: var(--tinta); background: var(--fondo); display: flex; flex-direction: column; height: 100dvh; }
  .app { width: 100%; max-width: 720px; margin: 0 auto; flex: 1; display: flex; flex-direction: column; min-height: 0; background: var(--fondo); }
  @media (min-width: 760px) { body { background: #dfe5ea; } .app { box-shadow: 0 0 0 1px var(--borde), 0 20px 60px -30px rgba(0,0,0,.35); } }

  header { background: var(--verde); color: #fff; padding: .7rem .9rem; padding-top: max(.7rem, env(safe-area-inset-top)); display: flex; align-items: center; gap: .7rem; }
  .avatar { width: 40px; height: 40px; border-radius: 50%; background: #fff; color: var(--verde); display: grid; place-items: center; font-weight: 700; font-size: 1.1rem; flex: none; }
  .quien { flex: 1; min-width: 0; line-height: 1.25; }
  .quien b { display: block; font-size: 1.02rem; }
  .quien small { font-size: .82rem; opacity: .9; display: flex; align-items: center; gap: .35rem; }
  .quien small::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #7ee2b8; }
  #nueva { flex: none; background: rgba(255,255,255,.14); color: #fff; border: 1px solid rgba(255,255,255,.45); border-radius: 999px; padding: .45rem .8rem; font: inherit; font-size: .82rem; cursor: pointer; min-height: 36px; }
  #nueva:hover { background: rgba(255,255,255,.24); }

  .franja { background: #fff8e1; border-bottom: 1px solid #f3e2a6; color: #5a4a12; font-size: .85rem; padding: .5rem .9rem; display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
  .franja a { flex: none; background: var(--verde); color: #fff; text-decoration: none; font-weight: 600; border-radius: 999px; padding: .4rem .8rem; font-size: .82rem; }
  .franja a:hover { background: var(--verde-osc); }

  #chat { flex: 1; overflow-y: auto; padding: 1rem .8rem; display: flex; flex-direction: column; gap: .55rem; scroll-behavior: smooth; }
  .m { max-width: 85%; padding: .6rem .85rem; border-radius: 16px; overflow-wrap: anywhere; background: #fff; align-self: flex-start; border-bottom-left-radius: 6px; box-shadow: 0 1px 1px rgba(0,0,0,.05); }
  .m p { margin: 0; white-space: pre-wrap; }
  .m p + p, .m .ops + p, .m p + .ops { margin-top: .45rem; }
  .m.paciente { background: var(--menta); align-self: flex-end; border-bottom-left-radius: 16px; border-bottom-right-radius: 6px; }
  .m.recepcion { border-left: 3px solid var(--sol); }
  .hora { display: block; font-size: .7rem; color: var(--gris); text-align: right; margin-top: .2rem; }
  .aviso { align-self: center; color: var(--gris); font-size: .85rem; text-align: center; padding: .2rem .5rem; }

  .ops { display: grid; gap: .4rem; }
  .ops button { text-align: left; background: #f4faf8; color: var(--verde-osc); border: 1.5px solid #bfe3d7; border-radius: 12px; padding: .6rem .75rem; font: inherit; font-weight: 600; cursor: pointer; min-height: 44px; }
  .ops button:hover:not(:disabled) { background: var(--menta); border-color: var(--verde); }
  .ops button:disabled { cursor: default; opacity: .55; }
  .ops button.elegido { opacity: 1; background: var(--verde); color: #fff; border-color: var(--verde); }

  .tarjeta { align-self: flex-start; max-width: 85%; background: #fff; border: 2px solid var(--verde); border-radius: 16px; overflow: hidden; }
  .tarjeta .tit { background: var(--verde); color: #fff; padding: .5rem .85rem; font-weight: 700; font-size: .92rem; }
  .tarjeta .cod { padding: .7rem .85rem .2rem; font-size: .82rem; color: var(--gris); }
  .tarjeta .cod b { display: block; font-size: 1.5rem; color: var(--tinta); letter-spacing: .04em; }
  .tarjeta .cta { margin: .6rem .85rem .85rem; padding: .7rem .8rem; background: #fff8e1; border-radius: 12px; font-size: .88rem; }
  .tarjeta .cta a { display: inline-block; margin-top: .45rem; background: var(--verde); color: #fff; text-decoration: none; font-weight: 600; border-radius: 999px; padding: .5rem .9rem; }

  .escribiendo { align-self: flex-start; background: #fff; border-radius: 16px; border-bottom-left-radius: 6px; padding: .75rem .9rem; display: flex; gap: .3rem; }
  .escribiendo i { width: 7px; height: 7px; border-radius: 50%; background: #9aa7b4; animation: salto 1.2s infinite ease-in-out; }
  .escribiendo i:nth-child(2) { animation-delay: .15s; } .escribiendo i:nth-child(3) { animation-delay: .3s; }
  @keyframes salto { 0%, 60%, 100% { transform: translateY(0); opacity: .5; } 30% { transform: translateY(-4px); opacity: 1; } }
  @media (prefers-reduced-motion: reduce) { .escribiendo i { animation: none; } #chat { scroll-behavior: auto; } }

  #rapidas { display: flex; gap: .45rem; overflow-x: auto; padding: .1rem .8rem .6rem; scrollbar-width: none; }
  #rapidas::-webkit-scrollbar { display: none; }
  #rapidas button { flex: none; background: #fff; color: var(--verde-osc); border: 1.5px solid var(--verde); border-radius: 999px; padding: .5rem .9rem; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; min-height: 40px; }
  #rapidas button:hover { background: var(--menta); }

  form { display: flex; gap: .5rem; padding: .65rem .7rem; padding-bottom: max(.65rem, env(safe-area-inset-bottom)); background: #fff; border-top: 1px solid var(--borde); }
  input { flex: 1; min-width: 0; padding: .75rem 1rem; border: 1.5px solid #c8d0d9; border-radius: 999px; font: inherit; font-size: 16px; background: #fff; }
  input:focus { outline: none; border-color: var(--verde); box-shadow: 0 0 0 3px rgba(18,100,90,.15); }
  #b { border: 0; border-radius: 50%; width: 48px; height: 48px; flex: none; background: var(--verde); color: #fff; display: grid; place-items: center; cursor: pointer; }
  #b:hover:not(:disabled) { background: var(--verde-osc); }
  #b:disabled { opacity: .45; cursor: default; }
  .sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
</style>
</head>
<body>
<div class="app">
<h1 class="sr">Turnos por chat de <?= $h($centro['nombre']) ?></h1>
<header>
  <div class="avatar" aria-hidden="true"><?= $h($inicial) ?></div>
  <div class="quien"><b><?= $h($centro['nombre']) ?></b><small>Asistente de turnos · en línea</small></div>
  <button type="button" id="nueva">Empezar de nuevo</button>
</header>
<?php if ($esDemo): ?>
<div class="franja"><span>Demo con datos ficticios. Probalo como si fueras paciente.</span><a href="https://turnosbot.com/#contacto" target="_top">Quiero uno</a></div>
<?php endif; ?>
<main id="chat" aria-live="polite"></main>
<div id="rapidas" hidden>
  <button type="button" data-t="Quiero sacar un turno">Quiero un turno</button>
  <button type="button" data-t="Quiero cambiar mi turno">Cambiar mi turno</button>
  <button type="button" data-t="Quiero cancelar mi turno">Cancelar un turno</button>
  <button type="button" data-t="¿Qué obras sociales atienden?">Obras sociales</button>
  <button type="button" data-t="¿Dónde están y en qué horario atienden?">Dirección y horarios</button>
</div>
<form id="f" autocomplete="off">
  <input id="t" maxlength="<?= (int) Config::get('max_caracteres') ?>" placeholder="Escribí tu mensaje" aria-label="Mensaje" required>
  <button id="b" aria-label="Enviar"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M3.4 20.4 21 12 3.4 3.6 3.4 10l12.6 2-12.6 2z"/></svg></button>
</form>
</div>
<script>
const ES_DEMO = <?= $esDemo ? 'true' : 'false' ?>;
const chat = document.getElementById('chat'), f = document.getElementById('f'), t = document.getElementById('t'), b = document.getElementById('b'), rapidas = document.getElementById('rapidas');
const CLAVE = 'turnos_token';
let token = null, ocupado = false;
try { token = localStorage.getItem(CLAVE); } catch (e) {}

const OPCION = /^\s*(\d{1,2})[.)]\s+(.+)$/;
const CODIGO = /c[oó]digo(?: de turno)? es ([A-Z]{1,3}-\d{3,6})/i;
const AVISO_VIEJO = /\n*Ojo: .*centro de prueba.*$/s;   // la franja de arriba ya lo dice

function abajo() { chat.scrollTop = chat.scrollHeight; }
function aviso(texto) {
  const d = document.createElement('div');
  d.className = 'aviso'; d.textContent = texto;
  chat.appendChild(d); abajo();
  return d;
}
/* Texto plano siempre (textContent): las líneas "1. …" se vuelven botones que mandan el número. */
function pintar(de, texto, hora, activas) {
  if (de === 'bot' && ES_DEMO) texto = texto.replace(AVISO_VIEJO, '');
  const d = document.createElement('div');
  d.className = 'm ' + de;
  let ops = null, parrafo = [];
  const cerrar = () => { if (parrafo.length) { const p = document.createElement('p'); p.textContent = parrafo.join('\n'); d.appendChild(p); parrafo = []; } };
  texto.split('\n').forEach(linea => {
    const m = de === 'bot' ? linea.match(OPCION) : null;
    if (m) {
      cerrar();
      if (!ops) { ops = document.createElement('div'); ops.className = 'ops'; d.appendChild(ops); }
      const btn = document.createElement('button');
      btn.type = 'button'; btn.textContent = m[2]; btn.dataset.n = m[1];
      btn.disabled = !activas;
      ops.appendChild(btn);
    } else {
      if (ops && linea.trim() !== '') ops = null;
      parrafo.push(linea);
    }
  });
  cerrar();
  if (hora) { const s = document.createElement('span'); s.className = 'hora'; s.textContent = hora; d.appendChild(s); }
  chat.appendChild(d);
  const c = de === 'bot' ? texto.match(CODIGO) : null;
  if (c) tarjeta(c[1]);
  abajo();
  return d;
}
function tarjeta(codigo) {
  const d = document.createElement('div');
  d.className = 'tarjeta';
  d.innerHTML = '<div class="tit">✓ Turno reservado</div><div class="cod">Código del turno<b></b></div>';
  d.querySelector('b').textContent = codigo;
  if (ES_DEMO) {
    const cta = document.createElement('div');
    cta.className = 'cta';
    cta.innerHTML = 'Así de fácil lo vive tu paciente, a cualquier hora.<br><a href="https://turnosbot.com/#contacto" target="_top">Quiero esto para mi centro</a>';
    d.appendChild(cta);
  }
  chat.appendChild(d);
}
function desactivarOpciones() { chat.querySelectorAll('.ops button').forEach(x => { x.disabled = true; }); }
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
  const ms = r.datos.mensajes || [];
  ms.forEach((m, i) => pintar(m.de, m.texto, m.hora, i === ms.length - 1));
  rapidas.hidden = ms.some(m => m.de === 'paciente');
}
async function enviar(texto, boton, visible) {
  texto = texto.trim();
  if (!texto || !token || ocupado) return;
  ocupado = true; b.disabled = true; rapidas.hidden = true;
  desactivarOpciones();
  if (boton) boton.classList.add('elegido');
  pintar('paciente', visible || texto, new Date().toTimeString().slice(0, 5));   // al bot va el número; en pantalla, el horario elegido
  const espera = document.createElement('div');
  espera.className = 'escribiendo'; espera.setAttribute('aria-label', 'Escribiendo');
  espera.innerHTML = '<i></i><i></i><i></i>';
  chat.appendChild(espera); abajo();
  try {
    const r = await pedir('mensaje', { token, texto });
    espera.remove();
    if (r.datos.respuesta) pintar('bot', r.datos.respuesta, new Date().toTimeString().slice(0, 5), true);
    else if (r.datos.estado === 'humano') aviso('Tu mensaje quedó para recepción. Te van a responder por acá.');
    else aviso(r.datos.error || 'No se pudo enviar. Probá de nuevo.');
  } catch (err) {
    espera.remove();
    aviso('Sin conexión. Probá de nuevo.');
  }
  ocupado = false; b.disabled = false;
  t.focus({ preventScroll: true });
}
f.addEventListener('submit', (e) => { e.preventDefault(); const v = t.value; t.value = ''; enviar(v); });
chat.addEventListener('click', (e) => { const x = e.target.closest('.ops button'); if (x && !x.disabled) enviar(x.dataset.n, x, x.textContent); });
rapidas.addEventListener('click', (e) => { const x = e.target.closest('button'); if (x) enviar(x.dataset.t); });
document.getElementById('nueva').addEventListener('click', () => {
  try { localStorage.removeItem(CLAVE); } catch (e) {}
  location.reload();
});
iniciar().catch(() => aviso('No se pudo iniciar el chat.'));
</script>
</body>
</html>
