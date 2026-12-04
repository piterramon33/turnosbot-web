<?php
// Pruebas del motor de agenda: php tests/prueba_agenda.php
// Usa un reloj fijo (viernes 27/11/2026 10:00) para que los resultados no dependan del día.
declare(strict_types=1);

$raiz = dirname(__DIR__);
$dbArchivo = sys_get_temp_dir() . '/turnos_agenda_' . getmypid() . '.sqlite';
putenv('GEMINI_URL=http://127.0.0.1:8765/v1beta');
putenv('GEMINI_API_KEY=clave-de-prueba');
putenv('BOT_DB_DSN=sqlite:' . $dbArchivo);
require $raiz . '/app/bootstrap.php';

$ok = 0;
$mal = 0;
function comprobar(string $nombre, bool $condicion, mixed $detalle = ''): void
{
    global $ok, $mal;
    $condicion ? $ok++ : $mal++;
    $extra = $condicion || $detalle === '' ? '' : '  → ' . (is_string($detalle) ? $detalle : json_encode($detalle, JSON_UNESCAPED_UNICODE));
    echo ($condicion ? '  ok   ' : '  FALLA ') . $nombre . $extra . "\n";
}
register_shutdown_function(static function () use ($dbArchivo): void {
    foreach (glob($dbArchivo . '*') as $f) {
        @unlink($f);
    }
});

$db = Db::pdo();
$centro = Prompt::centro();
$ahora = '2026-11-27 10:00';
$ag = new Agenda($db, $centro, static function () use (&$ahora): DateTimeImmutable {
    return new DateTimeImmutable($ahora);
});
$bot = new Bot(new Gemini('clave-de-prueba', 'gemini-3.6-flash', 'http://127.0.0.1:8765/v1beta'), $db);
$conv = static fn (): int => $bot->crearConversacion()['id'];
$servicio = static fn (string $id): array => array_values(array_filter($centro['servicios'], static fn ($s) => $s['id'] === $id))[0];
$prof = static fn (string $id): array => array_values(array_filter($centro['profesionales'], static fn ($p) => $p['id'] === $id))[0];
$libres = static fn (string $fecha, string $s, string $p): array => $ag->horasLibres(new DateTimeImmutable($fecha), $servicio($s), $prof($p));
$reservar = static fn (int $c, string $s, string $p, string $f, string $h, string $n = 'Ana Pérez'): array => $ag->reservar($c, $s, $p, $f, $h, $n, '261 555-0101', 'OSDE');
$cuantos = static fn (int $c): int => count($ag->misTurnos($c)['turnos']);

echo "Configuración y disponibilidad\n";
comprobar('centro.json es válido', Agenda::problemasDeConfiguracion($centro) === [], Agenda::problemasDeConfiguracion($centro));
$roto = $centro;
$roto['servicios'][0]['duracion_min'] = 40;
$roto['profesionales'][0]['agenda']['lun'] = [['08:10', '07:00']];
comprobar('detecta un centro.json mal armado', count(Agenda::problemasDeConfiguracion($roto)) === 2);
comprobar('lunes completo: turnos encadenados de 45 minutos', $libres('2026-11-30', 'kinesio', 'gimenez') === ['08:00', '08:45', '09:30', '10:15', '11:00', '11:45'], $libres('2026-11-30', 'kinesio', 'gimenez'));
comprobar('hoy: no ofrece horas pasadas ni a menos de 30 minutos', $libres('2026-11-27', 'kinesio', 'gimenez') === ['11:00', '11:45'], $libres('2026-11-27', 'kinesio', 'gimenez'));
$ahora = '2026-11-27 10:40';
comprobar('anticipación mínima de 30 minutos', $libres('2026-11-27', 'kinesio', 'gimenez') === ['11:45']);
$ahora = '2026-11-27 10:00';
comprobar('feriado: sin turnos', $libres('2026-12-08', 'kinesio', 'ortiz') === []);
comprobar('día que el profesional no atiende: sin turnos', $libres('2026-12-01', 'kinesio', 'gimenez') === []);
comprobar('fecha pasada: sin turnos', $libres('2026-11-26', 'kinesio', 'ortiz') === []);

$d = $ag->disponibilidad('kinesio');
comprobar('disponibilidad arranca hoy con lo que queda', $d['dias'][0]['fecha'] === '2026-11-27' && $d['dias'][0]['horas'] === ['11:00', '11:45'] && $d['dias'][0]['dia'] === 'viernes', $d['dias'][0]);
comprobar('disponibilidad cubre tres días con turnos', array_values(array_unique(array_column($d['dias'], 'fecha'))) === ['2026-11-27', '2026-11-28', '2026-11-30'], array_column($d['dias'], 'fecha'));
comprobar('avisa si el servicio requiere orden', $d['requiere_orden_medica'] === true && $ag->disponibilidad('rpg')['requiere_orden_medica'] === false);
$d = $ag->disponibilidad('kinesio', null, null, 'tarde');
comprobar('franja tarde filtra profesionales de mañana', $d['dias'][0]['profesional_id'] === 'ortiz' && min($d['dias'][0]['horas']) >= '13:00');
$d = $ag->disponibilidad('kinesio', '2026-11-30', 'ortiz', 'cualquiera', '18:00');
comprobar('hora preferida devuelve las más cercanas', $d['dias'][0]['horas'] === ['16:15', '17:00', '17:45', '18:30', '19:15'] && $d['dias'][0]['total_libres'] === 8, $d['dias'][0]);
comprobar('servicio desconocido', isset($ag->disponibilidad('masajes')['error'], $ag->disponibilidad('masajes')['servicios']));
comprobar('profesional que no hace ese servicio', isset($ag->disponibilidad('fono', null, 'gimenez')['error']));
comprobar('fecha mal escrita', isset($ag->disponibilidad('kinesio', '30/11/2026')['error']));
comprobar('más allá de 60 días', isset($ag->disponibilidad('kinesio', '2027-03-01')['error']));

echo "Reservar\n";
$c1 = $conv();
$c2 = $conv();
$r = $reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '08:00');
$codigo = $r['turno']['codigo'] ?? '';
comprobar('reserva correcta con código', ($r['ok'] ?? false) && preg_match('/^K-\d{4}$/', $codigo) === 1 && $r['turno']['dia'] === 'lunes' && $r['turno']['hora'] === '08:00', $r);
comprobar('el horario reservado deja de ofrecerse', !in_array('08:00', $libres('2026-11-30', 'kinesio', 'gimenez'), true));
$r = $reservar($c2, 'kinesio', 'gimenez', '2026-11-30', '08:00', 'Luis Gómez');
comprobar('mismo horario para otra persona: error con alternativas', isset($r['error']) && $r['horas_libres_ese_dia'][0] === '08:45', $r);
$reservar($c2, 'eval', 'gimenez', '2026-12-07', '08:00', 'Luis Gómez');
comprobar('después de un turno de 30 minutos, los de 45 se encadenan', $libres('2026-12-07', 'kinesio', 'gimenez') === ['08:30', '09:15', '10:00', '10:45', '11:30', '12:15'], $libres('2026-12-07', 'kinesio', 'gimenez'));
comprobar('hora fuera de la grilla', isset($reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '08:10')['error']));
comprobar('hora con formato inválido', isset($reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '8 hs')['error']));
comprobar('fecha inexistente', isset($reservar($c1, 'kinesio', 'gimenez', '2026-02-30', '08:45')['error']));
comprobar('fecha pasada', str_contains($reservar($c1, 'kinesio', 'ortiz', '2026-11-26', '14:00')['error'] ?? '', 'ya pasó'));
comprobar('feriado', str_contains($reservar($c1, 'kinesio', 'ortiz', '2026-12-08', '14:00')['error'] ?? '', 'feriado'));
comprobar('día que no atiende, con los que sí', str_contains($reservar($c1, 'kinesio', 'gimenez', '2026-12-01', '08:00')['error'] ?? '', 'no atiende los martes'));
comprobar('profesional que no hace el servicio', isset($reservar($c1, 'fono', 'gimenez', '2026-11-30', '08:45')['error']));
comprobar('nombre sin apellido', isset($ag->reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '08:45', 'Ana', '2615550101', 'OSDE')['error']));
comprobar('teléfono corto', isset($ag->reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '08:45', 'Ana Pérez', '123', 'OSDE')['error']));
comprobar('cobertura vacía', isset($ag->reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '08:45', 'Ana Pérez', '2615550101', ' ')['error']));
comprobar('los intentos fallidos no reservan nada', $cuantos($c1) === 1, $cuantos($c1));
$reservar($c1, 'fono', 'funes', '2026-12-01', '15:00');
$r = $reservar($c1, 'kinesio', 'ortiz', '2026-12-01', '15:30');
comprobar('el mismo paciente no puede tener dos turnos superpuestos', str_contains($r['error'] ?? '', 'superpone'), $r);
$t = $ag->misTurnos($c1)['turnos'];
comprobar('mis turnos: los de este chat, en orden', array_column($t, 'fecha') === ['2026-11-30', '2026-12-01'] && $cuantos($c2) === 1, $t);

echo "Cancelar y reprogramar\n";
comprobar('no se puede cancelar un turno de otro chat', isset($ag->cancelar($c2, $codigo)['error']));
$r = $ag->cancelar($c1, strtolower($codigo));
comprobar('cancelar libera el horario', ($r['ok'] ?? false) && !isset($r['aviso']) && in_array('08:00', $libres('2026-11-30', 'kinesio', 'gimenez'), true), $r);
comprobar('cancelar dos veces: error', isset($ag->cancelar($c1, $codigo)['error']));
$r = $reservar($c1, 'kinesio', 'gimenez', '2026-11-30', '08:45');
$codigo = $r['turno']['codigo'];
$r = $ag->reprogramar($c1, $codigo, '2026-11-30', '09:30');
comprobar('reprogramar conserva el código y mueve el horario', ($r['ok'] ?? false) && $r['turno']['codigo'] === $codigo && $r['turno']['hora'] === '09:30', $r);
comprobar('reprogramar libera el horario anterior', $libres('2026-11-30', 'kinesio', 'gimenez') === ['08:00', '08:45', '10:15', '11:00', '11:45'], $libres('2026-11-30', 'kinesio', 'gimenez'));
$reservar($c2, 'kinesio', 'gimenez', '2026-11-30', '11:00', 'Luis Gómez');
$r = $ag->reprogramar($c1, $codigo, '2026-11-30', '11:00');
comprobar('reprogramar a un horario ocupado: error y el turno queda donde estaba', isset($r['error']) && $ag->misTurnos($c1)['turnos'][0]['hora'] === '09:30', $r);
$r = $ag->reprogramar($c1, $codigo, '2026-12-02', '14:00', 'ortiz');
comprobar('reprogramar a otro profesional', ($r['turno']['profesional'] ?? '') === 'Lic. Martín Ortiz' && $r['turno']['fecha'] === '2026-12-02', $r);
comprobar('no se puede reprogramar un turno de otro chat', isset($ag->reprogramar($c2, $codigo, '2026-12-02', '14:45')['error']));
$ahora = '2026-12-01 20:00';
$r = $ag->cancelar($c1, $codigo);
comprobar('cancelar con menos de 24 horas avisa', isset($r['ok'], $r['aviso']), $r);
$ahora = '2026-12-01 16:00';
comprobar('un turno que ya pasó no se puede cancelar', isset($ag->cancelar($c1, $ag->misTurnos($c1)['turnos'][0]['codigo'] ?? 'K-0000')['error']) || $cuantos($c1) === 0);
$ahora = '2026-11-27 10:00';

echo "Series de sesiones\n";
$c3 = $conv();
$p = $ag->proponerSerie('kinesio', 'gimenez', '2026-12-14', '09:30', ['lun', 'mie', 'vie'], 10);
$esperadas = ['2026-12-14', '2026-12-16', '2026-12-18', '2026-12-21', '2026-12-23', '2026-12-28', '2026-12-30', '2027-01-04', '2027-01-06', '2027-01-08'];
comprobar('propone 10 sesiones salteando feriados', array_column($p['sesiones'], 'fecha') === $esperadas && $p['salteadas_por_feriado'] === ['2026-12-25', '2027-01-01'] && $p['todas_libres'] === true, $p);
comprobar('proponer no reserva nada', $cuantos($c3) === 0);
$reservar($c2, 'kinesio', 'gimenez', '2026-12-16', '09:30', 'Luis Gómez');
$p = $ag->proponerSerie('kinesio', 'gimenez', '2026-12-14', '09:30', ['lun', 'mie', 'vie'], 10);
comprobar('marca la sesión ocupada y sugiere otras horas', $p['todas_libres'] === false && $p['sesiones'][1]['estado'] === 'no disponible' && $p['sesiones'][1]['otras_horas'] !== [], $p['sesiones'][1]);
$sesiones = array_map(static fn (array $s): array => ['fecha' => $s['fecha'], 'hora' => $s['hora']], $p['sesiones']);
$r = $ag->reservarSerie($c3, 'kinesio', 'gimenez', $sesiones, 'Marta Ruiz', '2615550199', 'particular');
comprobar('serie con un horario ocupado: no se reserva ninguna', str_contains($r['error'] ?? '', 'ninguna') && $cuantos($c3) === 0, $r);
$repetida = $sesiones;
$repetida[1] = $repetida[0];
$r = $ag->reservarSerie($c3, 'kinesio', 'gimenez', $repetida, 'Marta Ruiz', '2615550199', 'particular');
comprobar('serie con una sesión repetida: no se reserva ninguna', isset($r['error']) && $cuantos($c3) === 0, $r);
$sesiones[1]['hora'] = $p['sesiones'][1]['otras_horas'][0];
$r = $ag->reservarSerie($c3, 'kinesio', 'gimenez', $sesiones, 'Marta Ruiz', '2615550199', 'particular');
comprobar('serie corregida: se reservan las 10 con el mismo número de serie', ($r['ok'] ?? false) && count($r['turnos']) === 10 && $cuantos($c3) === 10
    && (int) $db->query("SELECT COUNT(DISTINCT serie_id) FROM turnos WHERE conversacion_id = $c3")->fetchColumn() === 1, $r['error'] ?? '');
comprobar('día que el profesional no atiende en la serie', isset($ag->proponerSerie('kinesio', 'gimenez', '2026-12-14', '09:30', ['mar'], 5)['dias_que_atiende']));
comprobar('serie de una sola sesión o de 21: error', isset($ag->proponerSerie('kinesio', 'gimenez', '2026-12-14', '09:30', ['lun'], 1)['error'], $ag->proponerSerie('kinesio', 'gimenez', '2026-12-14', '09:30', ['lun'], 21)['error']));
$p = $ag->proponerSerie('kinesio', 'gimenez', '2027-01-18', '09:30', ['lun'], 5);
comprobar('serie que no entra en 60 días avisa cuántas entran', count($p['sesiones']) === 2 && isset($p['aviso']), $p);
$c4 = $conv();
$p = $ag->proponerSerie('kinesio', 'ortiz', '2026-11-30', '14:00', ['lun', 'mar', 'mie', 'jue', 'vie'], 20);
$s20 = array_map(static fn (array $s): array => ['fecha' => $s['fecha'], 'hora' => $s['hora']], $p['sesiones']);
$r1 = $ag->reservarSerie($c4, 'kinesio', 'ortiz', $s20, 'Jorge Díaz', '2615550177', 'OSEP');
$p = $ag->proponerSerie('kinesio', 'ortiz', '2026-11-30', '14:45', ['lun', 'mar', 'mie', 'jue', 'vie'], 6);
$r2 = $ag->reservarSerie($c4, 'kinesio', 'ortiz', array_map(static fn (array $s): array => ['fecha' => $s['fecha'], 'hora' => $s['hora']], $p['sesiones']), 'Laura Díaz', '2615550177', 'OSEP');
comprobar('tope de 25 turnos pendientes por chat', ($r1['ok'] ?? false) && str_contains($r2['error'] ?? '', '25') && $cuantos($c4) === 20, $r2);

echo "Fuera de horario\n";
$f = static fn (string $t): bool => $ag->fueraDeHorario(new DateTimeImmutable($t));
comprobar('detecta dentro y fuera del horario de recepción', !$f('2026-11-27 10:00') && $f('2026-11-27 23:00') && $f('2026-11-29 11:00') && !$f('2026-11-28 12:59') && $f('2026-11-28 13:00') && $f('2026-12-08 10:00'));
$ahora = '2026-11-27 23:30';
$c5 = $conv();
$reservar($c5, 'rpg', 'gimenez', '2026-12-09', '08:00', 'Nora Vega');
comprobar('guarda si el turno se tomó fuera de horario', (int) $db->query("SELECT fuera_de_horario FROM turnos WHERE conversacion_id = $c5")->fetchColumn() === 1
    && (int) $db->query("SELECT fuera_de_horario FROM turnos WHERE conversacion_id = $c3 LIMIT 1")->fetchColumn() === 0);
$ahora = '2026-11-27 10:00';

echo "Herramientas\n";
$nombres = array_column(Herramientas::declaraciones(), 'name');
comprobar('ocho herramientas registradas', $nombres === ['derivar_a_recepcion', 'ver_disponibilidad', 'reservar_turno', 'mis_turnos', 'cancelar_turno', 'reprogramar_turno', 'proponer_serie', 'reservar_serie'], $nombres);
comprobar('las declaraciones se pueden enviar como JSON', json_encode(Herramientas::declaraciones()) !== false && !isset(Herramientas::declaraciones()[3]['parameters']));
$c6 = $conv();
$r = Herramientas::ejecutar('ver_disponibilidad', ['servicio_id' => 'to', 'franja' => 'mañana'], ['conversacion_id' => $c6]);
comprobar('ver_disponibilidad por herramienta', ($r['dias'][0]['profesional_id'] ?? '') === 'sosa', $r);
$r = Herramientas::ejecutar('reservar_turno', ['servicio_id' => 'to', 'profesional_id' => 'sosa', 'fecha' => $r['dias'][0]['fecha'], 'hora' => $r['dias'][0]['horas'][0],
    'paciente_nombre' => 'Rosa Luna', 'paciente_telefono' => '+54 9 261 555-0142', 'cobertura' => 'PAMI'], ['conversacion_id' => $c6]);
comprobar('reservar_turno por herramienta', $r['ok'] ?? false, $r);
$r = Herramientas::ejecutar('reservar_turno', ['servicio_id' => 'to'], ['conversacion_id' => $c6]);
comprobar('faltan argumentos: error claro, sin excepción', isset($r['error']), $r);
$r = Herramientas::ejecutar('proponer_serie', ['servicio_id' => 'to', 'profesional_id' => 'sosa', 'fecha_inicio' => '2026-12-01', 'hora' => '08:00', 'dias' => 'martes', 'cantidad' => '4'], ['conversacion_id' => $c6]);
comprobar('tipos equivocados en los argumentos: error claro', isset($r['error']), $r);
comprobar('cada llamada queda en el registro', (int) $db->query("SELECT COUNT(*) FROM registro WHERE tipo = 'herramienta' AND conversacion_id = $c6")->fetchColumn() === 4);

echo "Concurrencia\n";
$lunes = (new DateTimeImmutable('monday next week'))->format('Y-m-d');
$procesos = [];
for ($i = 0; $i < 6; $i++) {
    $procesos[] = proc_open(['php', __DIR__ . '/reservar_cli.php', $lunes, '08:00', (string) $i], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos[$i]);
}
$salidas = [];
foreach ($procesos as $i => $proceso) {
    $salidas[] = trim((string) stream_get_contents($tubos[$i][1]));
    proc_close($proceso);
}
comprobar('seis reservas simultáneas del mismo horario: entra una sola', count(array_keys($salidas, 'ok', true)) === 1 && count(array_keys($salidas, 'error', true)) === 5, $salidas);

echo "De punta a punta con el Gemini de mentira\n";
$fake = proc_open(['php', '-S', '127.0.0.1:8765', __DIR__ . '/fake_gemini.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $t);
for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', 8765, $e, $m, 0.1)); $i++) {
    usleep(100_000);
}
$c7 = $conv();
$r = $bot->responder($c7, 'RESERVA un turno de kinesio');
proc_terminate($fake);
$fila = $db->query("SELECT t.codigo, p.nombre, p.telefono FROM turnos t JOIN pacientes p ON p.id = t.paciente_id WHERE t.conversacion_id = $c7")->fetch();
comprobar('el bot consulta, reserva y el turno queda en la base', str_contains($r, '"ok":true') && $fila && $fila['nombre'] === 'Ana Pérez' && $fila['telefono'] === '2615550101', $r);

echo "\n$ok correctas, $mal fallidas\n";
exit($mal === 0 ? 0 : 1);
