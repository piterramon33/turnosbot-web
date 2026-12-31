<?php
declare(strict_types=1);

/**
 * Modo de respaldo de la demo: si la IA no responde (falta la clave, error de la
 * API, sin saldo), el bot sigue atendiendo con reglas simples sobre los datos de
 * ejemplo de app/centro.json y el mismo motor de agenda (dar, cambiar y cancelar
 * turnos). El estado de cada conversación se guarda en data/respaldo/.
 */
final class Respaldo
{
    private const DIAS_CORTOS = ['dom', 'lun', 'mar', 'mie', 'jue', 'vie', 'sab'];
    private const DIAS_LARGOS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    private const DIAS_SEMANA = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];   // como los deja normalizar()
    private const AVISO_DEMO = 'Ojo: Centro Kinea es un centro de prueba y todo lo que ves acá son datos de ejemplo.';
    private const PIDE_PERSONA = '/\b(hablar con (alguien|una persona|recepcion)|persona real|humano|recepcionista|operador|reclamo|queja)\b/';

    private array $estado = [];

    private function __construct(private readonly int $convId, private readonly array $centro, private readonly Agenda $agenda)
    {
    }

    public static function responder(int $convId, string $texto): string
    {
        $r = new self($convId, Prompt::centro(), Agenda::instancia());
        $r->estado = $r->leerEstado();
        $respuesta = trim($r->procesar($texto));
        if (empty($r->estado['aviso']) && !empty($r->centro['es_demo'])) {
            $r->estado['aviso'] = true;
            $respuesta .= "\n\n" . self::AVISO_DEMO;
        }
        $r->guardarEstado();
        return $respuesta;
    }

    // ------------------------------------------------------------------ conversación

    private function procesar(string $texto): string
    {
        $t = self::normalizar($texto);
        $paso = (string) ($this->estado['paso'] ?? '');
        $oferta = !empty($this->estado['oferta']);
        unset($this->estado['oferta']);
        if ($oferta && $paso === '' && self::esSi($t)) {
            return $this->empezarReserva($t);
        }
        if ($oferta && $paso === '' && self::esNo($t)) {
            return 'Dale. Si necesitás algo más, escribime.';
        }

        if ($this->esUrgencia($t)) {
            $this->limpiar();
            return (string) $this->centro['urgencias'];
        }
        if ($paso !== '' && preg_match('/\b(salir|empezar de nuevo|olvidate|dejalo|deja nomas|no quiero nada)\b/', $t)) {
            $this->limpiar();
            return 'Listo, lo dejamos ahí. ' . $this->menu();
        }
        // Un pedido nuevo y claro corta el paso en el que estábamos.
        $intencion = $this->intencionAccion($t);
        // "el turno del martes a las 14:45" mientras se cambia un turno es elegir, no reservar otro.
        if ($intencion === 'reservar' && $paso === 'cambiar_horario' && $this->detectarServicio($t) === null
            && ($this->detectarDia($t) !== null || self::horasPedidas($t) !== [])) {
            $intencion = null;
        }
        if ($intencion !== null && !($paso !== '' && str_starts_with($paso, $intencion))) {
            $this->limpiar();
            return match ($intencion) {
                'reservar' => $this->empezarReserva($t),
                'cancelar' => $this->empezarCancelacion($t, 'cancelar'),
                'cambiar' => $this->empezarCancelacion($t, 'cambiar'),
                'ver' => $this->listarTurnos(),
            };
        }

        // "Hablar con una persona" no es la opción 1 ni el nombre del paciente: se contesta y el paso queda abierto.
        if ($paso !== '' && preg_match(self::PIDE_PERSONA, $t)) {
            return (string) $this->informacion($t);
        }
        if ($paso !== '') {
            $r = $this->continuar($paso, $t, $texto);
            if ($r !== null) {
                return $r;
            }
        }
        return $this->informacion($t) ?? $this->noEntendi();
    }

    /** Sigue el paso pendiente. Devuelve null si el mensaje no corresponde al paso. */
    private function continuar(string $paso, string $t, string $original): ?string
    {
        switch ($paso) {
            case 'reservar_servicio':
                $servicio = $this->detectarServicio($t) ?? $this->porNumero($t, array_column($this->centro['servicios'], 'id'));
                if ($servicio === null) {
                    return $this->conInfo($t, $this->preguntarServicio());
                }
                $this->estado['servicio'] = $servicio;
                return $this->ofrecerHorarios($t);

            case 'reservar_horario':
            case 'cambiar_horario':
                if (preg_match('/\b(otro|otros|otra|mas|siguiente|despues|ninguno|ninguna)\b/', $t) && $this->detectarDia($t) === null && !preg_match('/\b(manana|tarde)\b/', $t)) {
                    $ultimo = end($this->estado['opciones']);
                    $this->estado['desde'] = (new DateTimeImmutable($ultimo['fecha']))->modify('+1 day')->format('Y-m-d');
                    return $this->ofrecerHorarios($t, false);
                }
                $opcion = $this->elegirOpcion($t);
                if ($opcion === null) {
                    $dia = $this->detectarDia($t);
                    $horas = self::horasPedidas($t);
                    $horaSinOferta = $horas !== [] && array_intersect($horas, array_column($this->estado['opciones'] ?? [], 'hora')) === [];
                    if ($dia !== null || $horaSinOferta || preg_match('/\b(manana|tarde)\b/', $t) || $this->detectarProfesional($t) !== null) {
                        unset($this->estado['desde']);
                        $oferta = $this->ofrecerHorarios($t);
                        // Pidió día y hora de un turno libre que no estaba en la lista: se toma directo.
                        $opcion = $dia !== null && $horas !== [] ? $this->elegirOpcion($t) : null;
                        if ($opcion === null) {
                            return $oferta;
                        }
                    }
                }
                if ($opcion === null) {
                    return $this->conInfo($t, 'Decime el número de la opción que te queda mejor, o pedime otro día o franja (mañana o tarde).');
                }
                $this->estado['elegido'] = $opcion;
                if ($paso === 'cambiar_horario') {
                    $this->estado['paso'] = 'cambiar_confirmar';
                    $turno = $this->estado['turno'];
                    return 'Entonces cambio tu turno ' . $turno['codigo'] . ' al ' . self::fechaCorta($opcion['fecha']) . ' a las ' . self::horaCorta($opcion['hora'])
                        . ' con ' . $opcion['profesional'] . '. ¿Lo confirmo?';
                }
                if (!empty($this->estado['paciente'])) {
                    return $this->resumenReserva();
                }
                $this->estado['paso'] = 'reservar_nombre';
                return 'Perfecto, ' . self::fechaCorta($opcion['fecha']) . ' a las ' . self::horaCorta($opcion['hora']) . ' con ' . $opcion['profesional']
                    . '. ¿Me pasás el nombre y apellido del paciente?';

            case 'reservar_nombre':
                $nombre = trim((string) preg_replace('/\s+/u', ' ', preg_replace('/^(soy|me llamo|mi nombre es|es|a nombre de)\s+/iu', '', trim($original))));
                if (!preg_match("/^\p{L}[\p{L} .'-]+$/u", $nombre) || !str_contains($nombre, ' ') || mb_strlen($nombre) > 80) {
                    return $this->conInfo($t, 'Necesito el nombre y apellido del paciente, por ejemplo "Ana Pérez".');
                }
                $this->estado['nombre'] = mb_convert_case($nombre, MB_CASE_TITLE);
                $this->estado['paso'] = 'reservar_telefono';
                return 'Gracias, ' . explode(' ', $this->estado['nombre'])[0] . '. ¿A qué teléfono te podemos contactar? Con código de área, por ejemplo 261 555 1234.';

            case 'reservar_telefono':
                $tel = (string) preg_replace('/\D+/', '', $original);
                if (strlen($tel) < 8 || strlen($tel) > 15) {
                    return $this->conInfo($t, 'Pasame un teléfono con código de área, de 8 a 15 números (por ejemplo 261 555 1234).');
                }
                $this->estado['telefono'] = $tel;
                $this->estado['paso'] = 'reservar_cobertura';
                return '¿Tenés obra social o prepaga, o venís particular? Trabajamos con ' . self::lista($this->centro['obras_sociales']) . '.';

            case 'reservar_cobertura':
                $cobertura = $this->detectarCobertura($t, $original);
                if ($cobertura === null) {
                    return $this->conInfo($t, '¿Con qué obra social venís, o es particular?');
                }
                $this->estado['cobertura'] = $cobertura;
                $this->estado['paciente'] = true;
                return $this->resumenReserva();

            case 'reservar_confirmar':
                if (self::esSi($t)) {
                    return $this->reservar();
                }
                if (self::esNo($t)) {
                    $this->estado['paso'] = 'reservar_horario';
                    return 'Dale, no reservé nada. ¿Querés que te muestre otros horarios? Escribime "otros horarios" o decime qué día te queda mejor.';
                }
                return $this->conInfo($t, '¿Te reservo ese turno? Respondeme sí o no.');

            case 'cancelar_elegir':
            case 'cambiar_elegir':
                $turno = $this->turnoElegido($t);
                if ($turno === null) {
                    return $this->conInfo($t, 'Decime el número o el código del turno (por ejemplo ' . ($this->estado['turnos'][0]['codigo'] ?? 'K-1234') . ').');
                }
                return $this->despuesDeElegirTurno($turno, $paso === 'cancelar_elegir' ? 'cancelar' : 'cambiar', $t);

            case 'cancelar_confirmar':
                if (self::esSi($t)) {
                    return $this->cancelar();
                }
                if (self::esNo($t)) {
                    $this->limpiar();
                    return 'Perfecto, el turno sigue en pie. ¿Te ayudo con algo más?';
                }
                return $this->conInfo($t, '¿Cancelo el turno ' . $this->estado['turno']['codigo'] . '? Respondeme sí o no.');

            case 'cambiar_confirmar':
                if (self::esSi($t)) {
                    return $this->reprogramar();
                }
                if (self::esNo($t)) {
                    $this->estado['paso'] = 'cambiar_horario';
                    return 'Dale, tu turno quedó como estaba. ¿Te muestro otros horarios? Decime "otros" o qué día preferís.';
                }
                return $this->conInfo($t, '¿Confirmo el cambio? Respondeme sí o no.');
        }
        return null;
    }

    // ------------------------------------------------------------------ reservar

    private function empezarReserva(string $t): string
    {
        $this->estado['paso'] = 'reservar_servicio';
        $servicio = $this->detectarServicio($t);
        if ($servicio === null) {
            return $this->preguntarServicio();
        }
        $this->estado['servicio'] = $servicio;
        return $this->ofrecerHorarios($t);
    }

    private function preguntarServicio(): string
    {
        $lineas = [];
        foreach ($this->centro['servicios'] as $i => $s) {
            $lineas[] = ($i + 1) . '. ' . $s['nombre'];
        }
        return "¡Dale! ¿Para qué servicio es el turno?\n" . implode("\n", $lineas) . "\nSi es la primera vez, te conviene la evaluación inicial.";
    }

    /** Busca horarios libres según lo que pidió la persona y los ofrece numerados. */
    private function ofrecerHorarios(string $t, bool $leerPreferencias = true): string
    {
        $cambio = str_starts_with((string) ($this->estado['paso'] ?? ''), 'cambiar');
        $servicioId = (string) $this->estado['servicio'];
        if ($leerPreferencias) {
            if (preg_match('/\b(por|a|de|en) la manana\b|\btemprano\b/', $t)) {
                $this->estado['franja'] = 'mañana';
            } elseif (preg_match('/\b(por|a|de|en) la tarde\b|\btarde\b/', $t)) {
                $this->estado['franja'] = 'tarde';
            } elseif (self::horasPedidas($t) !== []) {
                unset($this->estado['franja']);   // una hora puntual pesa más que la franja pedida antes
            }
            $dia = $this->detectarDia($t);
            if ($dia !== null) {
                $this->estado['desde'] = $dia;
            }
            $prof = $this->detectarProfesional($t);
            if ($prof !== null) {
                $this->estado['profesional'] = $prof;
            }
            $horas = self::horasPedidas($t);
            if ($horas !== []) {
                // "a las 3" puede ser 03:00 o 15:00: se busca la que cae en horario de atención.
                $this->estado['hora_preferida'] = $horas[0] < '08:00' ? end($horas) : $horas[0];
            }
        }
        $prof = $this->estado['profesional'] ?? null;
        if ($prof !== null && !in_array($servicioId, $this->profesionalPorId($prof)['servicios'] ?? [], true)) {
            $prof = null;
            unset($this->estado['profesional']);
        }
        $r = $this->agenda->disponibilidad($servicioId, $this->estado['desde'] ?? null, $prof, $this->estado['franja'] ?? 'cualquiera', $this->estado['hora_preferida'] ?? null);
        if (isset($r['error'])) {
            unset($this->estado['desde'], $this->estado['profesional'], $this->estado['hora_preferida']);
            $r = $this->agenda->disponibilidad($servicioId, null, null, $this->estado['franja'] ?? 'cualquiera');
        }
        $opciones = [];
        foreach ($r['dias'] ?? [] as $d) {
            foreach (self::masCercanas($d['horas'], $this->estado['hora_preferida'] ?? null, 2) as $hora) {
                $opciones[] = ['fecha' => $d['fecha'], 'hora' => $hora, 'profesional_id' => $d['profesional_id'], 'profesional' => $d['profesional']];
            }
        }
        usort($opciones, static fn (array $a, array $b): int => [$a['fecha'], $a['hora']] <=> [$b['fecha'], $b['hora']]);
        $opciones = array_slice($opciones, 0, 4);
        $servicio = $this->servicioPorId($servicioId);
        if ($opciones === []) {
            $habiaPreferencias = isset($this->estado['franja']) || isset($this->estado['desde']) || isset($this->estado['profesional']) || isset($this->estado['hora_preferida']);
            unset($this->estado['franja'], $this->estado['desde'], $this->estado['profesional'], $this->estado['hora_preferida']);
            if ($habiaPreferencias) {
                return 'Con esa preferencia no encontré horarios libres de ' . $servicio['nombre'] . ', así que te paso los más cercanos. ' . $this->ofrecerHorarios('', false);
            }
            return 'Por ahora no hay horarios libres de ' . $servicio['nombre'] . ' en los próximos días. ¿Querés que te muestre otro servicio?';
        }
        $this->estado['opciones'] = $opciones;
        $this->estado['paso'] = $cambio ? 'cambiar_horario' : 'reservar_horario';
        $lineas = [];
        foreach ($opciones as $i => $o) {
            $lineas[] = ($i + 1) . '. ' . ucfirst(self::fechaCorta($o['fecha'])) . ' a las ' . self::horaCorta($o['hora']) . ' con ' . $o['profesional'];
        }
        $intro = 'Para ' . $servicio['nombre'] . ' (' . $servicio['duracion_min'] . ' min) tengo estos horarios:';
        $cierre = '¿Cuál te queda mejor? Decime el número, o pedime otro día o franja.';
        if (!$cambio && !empty($servicio['requiere_orden'])) {
            $cierre = 'Este servicio requiere orden médica. ' . $cierre;
        }
        return $intro . "\n" . implode("\n", $lineas) . "\n" . $cierre;
    }

    /**
     * Opción de la lista que eligió la persona, por número ("la 2"), por orden ("el primero")
     * o por día y hora ("el martes a las 14:45"). Null si no queda una sola posible.
     */
    private function elegirOpcion(string $t): ?array
    {
        $opciones = $this->estado['opciones'] ?? [];
        if ($opciones === [] || preg_match('/\b(proxima semana|semana que viene)\b/', $t)) {
            return null;
        }
        // "El lunes no puedo", "lunes o martes": no está eligiendo un horario puntual.
        preg_match_all('/\b(?:' . implode('|', self::DIAS_SEMANA) . ')\b/', $t, $dias);
        if (count(array_unique($dias[0])) > 1 || preg_match('/\bno (puedo|podria|me sirve|me queda|llego|quiero|tengo)\b/', $t)) {
            return null;
        }
        $horas = self::horasPedidas($t);
        $hayDia = $this->detectarDia($t) !== null;
        $prof = $this->detectarProfesional($t);
        // Si nombró día, hora o profesional, nunca se elige una opción que no los cumpla.
        $posibles = array_filter($opciones, fn (array $o): bool => ($horas === [] || in_array($o['hora'], $horas, true))
            && (!$hayDia || $this->coincideDia($o['fecha'], $t))
            && ($prof === null || $o['profesional_id'] === $prof));
        $unica = count($posibles) === 1 ? reset($posibles) : null;
        if ($horas !== [] || $posibles === []) {
            return $unica;
        }
        if ($this->numeroDeDia($t) === null && preg_match('/^\D*(\d{1,2})\D*$/', $t, $m)) {
            return $posibles[(int) $m[1] - 1] ?? null;
        }
        $enOrden = array_values($posibles);
        $ordinales = ['primer' => 1, 'primero' => 1, 'primera' => 1, 'segundo' => 2, 'segunda' => 2, 'tercero' => 3, 'tercera' => 3, 'tercer' => 3, 'cuarto' => 4, 'cuarta' => 4,
            'ultimo' => count($enOrden), 'ultima' => count($enOrden)];
        if (!$hayDia) {
            $ordinales += ['uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4];
        }
        foreach ($ordinales as $palabra => $n) {
            if (preg_match('/\b' . $palabra . '\b/', $t)) {
                return $enOrden[$n - 1] ?? null;
            }
        }
        // "El martes" a secas alcanza si ese día tiene un solo horario en la lista.
        $dia = '(?:' . implode('|', self::DIAS_SEMANA) . '|manana|hoy)';
        $soloDia = '/^(?:(?:si|dale|ok|bueno|perfecto|genial|mejor) )*(?:para )?(?:el )?' . $dia . '(?: \d{1,2}(?:\/\d{1,2})?)?(?: (?:me sirve|esta bien|por favor|dale|perfecto|gracias))*$/';
        return $hayDia && preg_match($soloDia, $t) ? $unica : null;
    }

    /** ¿La fecha de una opción es el día que nombró la persona? */
    private function coincideDia(string $fecha, string $t): bool
    {
        $semana = self::diaDeSemana($t);
        $numero = $this->numeroDeDia($t);
        if ($semana === null && $numero === null || preg_match('/\b\d{1,2}\/\d{1,2}\b/', $t)) {
            return $fecha === $this->detectarDia($t);
        }
        $d = new DateTimeImmutable($fecha);
        return ($semana === null || $semana === (int) $d->format('w')) && ($numero === null || $numero === (int) $d->format('j'));
    }

    private function resumenReserva(): string
    {
        $o = $this->estado['elegido'];
        $s = $this->servicioPorId((string) $this->estado['servicio']);
        $this->estado['paso'] = 'reservar_confirmar';
        return 'Te resumo: ' . $s['nombre'] . ' con ' . $o['profesional'] . ', ' . self::fechaCorta($o['fecha']) . ' a las ' . self::horaCorta($o['hora'])
            . ', a nombre de ' . $this->estado['nombre'] . ' (' . $this->estado['cobertura'] . '). ¿Te lo reservo?';
    }

    private function reservar(): string
    {
        $o = $this->estado['elegido'];
        $r = $this->agenda->reservar($this->convId, (string) $this->estado['servicio'], $o['profesional_id'], $o['fecha'], $o['hora'],
            (string) $this->estado['nombre'], (string) $this->estado['telefono'], (string) $this->estado['cobertura']);
        if (isset($r['error'])) {
            $this->estado['paso'] = 'reservar_horario';
            unset($this->estado['desde']);
            return 'No pude reservarlo: ' . self::sinPunto((string) $r['error']) . '. ' . $this->ofrecerHorarios('', false);
        }
        $turno = $r['turno'];
        $this->limpiar(true);
        $texto = '¡Listo! Te reservé ' . $turno['servicio'] . ' con ' . $turno['profesional'] . ' el ' . self::fechaCorta($turno['fecha']) . ' a las '
            . self::horaCorta($turno['hora']) . '. Tu código de turno es ' . $turno['codigo'] . '.';
        if (!empty($turno['requiere_orden_medica'])) {
            $texto .= ' Acordate de traer la orden médica, el DNI y la credencial.';
        } else {
            $texto .= ' Traé el DNI y la credencial de la obra social.';
        }
        return $texto . ' Si necesitás cambiarlo o cancelarlo, escribime acá.';
    }

    // ------------------------------------------------------------------ cancelar y cambiar

    private function empezarCancelacion(string $t, string $accion): string
    {
        $turnos = $this->agenda->misTurnos($this->convId)['turnos'] ?? [];
        if ($turnos === []) {
            $this->limpiar();
            return 'No encontré turnos pendientes reservados desde este chat. En esta demo podés reservar uno primero y después probar ' . ($accion === 'cancelar' ? 'cancelarlo' : 'cambiarlo') . '. ¿Te doy un turno?';
        }
        $this->estado['turnos'] = $turnos;
        $turno = $this->turnoElegido($t, false);
        if ($turno === null && count($turnos) === 1) {
            $turno = $turnos[0];
        }
        if ($turno !== null) {
            return $this->despuesDeElegirTurno($turno, $accion, $t);
        }
        $this->estado['paso'] = $accion . '_elegir';
        $lineas = [];
        foreach ($turnos as $i => $tu) {
            $lineas[] = ($i + 1) . '. ' . $tu['codigo'] . ': ' . $tu['servicio'] . ', ' . self::fechaCorta($tu['fecha']) . ' a las ' . self::horaCorta($tu['hora']);
        }
        return 'Tenés estos turnos:' . "\n" . implode("\n", $lineas) . "\n" . '¿Cuál querés ' . ($accion === 'cancelar' ? 'cancelar' : 'cambiar') . '?';
    }

    private function despuesDeElegirTurno(array $turno, string $accion, string $t): string
    {
        $this->estado['turno'] = $turno;
        $descripcion = $turno['servicio'] . ' con ' . $turno['profesional'] . ' el ' . self::fechaCorta($turno['fecha']) . ' a las ' . self::horaCorta($turno['hora']);
        if ($accion === 'cancelar') {
            $this->estado['paso'] = 'cancelar_confirmar';
            return 'Tu turno ' . $turno['codigo'] . ' es de ' . $descripcion . '. ¿Lo cancelo?';
        }
        $this->estado['paso'] = 'cambiar_horario';
        $this->estado['servicio'] = $this->servicioIdPorNombre($turno['servicio']);
        return 'Tu turno ' . $turno['codigo'] . ' es de ' . $descripcion . '. ' . $this->ofrecerHorarios($t);
    }

    private function turnoElegido(string $t, bool $aceptarNumero = true): ?array
    {
        $turnos = $this->estado['turnos'] ?? [];
        if (preg_match('/\b([a-z]{1,2})[- ]?(\d{4})\b/', $t, $m)) {
            $codigo = strtoupper($m[1]) . '-' . $m[2];
            foreach ($turnos as $tu) {
                if ($tu['codigo'] === $codigo) {
                    return $tu;
                }
            }
        }
        if ($aceptarNumero && preg_match('/^\D*(\d{1,2})\D*$/', $t, $m) && (int) $m[1] >= 1 && (int) $m[1] <= count($turnos)) {
            return $turnos[(int) $m[1] - 1];
        }
        return null;
    }

    private function cancelar(): string
    {
        $turno = $this->estado['turno'];
        $r = $this->agenda->cancelar($this->convId, $turno['codigo']);
        $this->limpiar(true);
        if (isset($r['error'])) {
            return 'No pude cancelarlo: ' . self::sinPunto((string) $r['error']) . '. ¿Te ayudo con otra cosa?';
        }
        $texto = 'Listo, cancelé tu turno ' . $turno['codigo'] . ' del ' . self::fechaCorta($turno['fecha']) . '.';
        if (isset($r['aviso'])) {
            $texto .= ' Como faltaban menos de 24 horas, recepción puede tenerlo en cuenta.';
        }
        return $texto . ' Si querés, te doy otro turno.';
    }

    private function reprogramar(): string
    {
        $turno = $this->estado['turno'];
        $o = $this->estado['elegido'];
        $r = $this->agenda->reprogramar($this->convId, $turno['codigo'], $o['fecha'], $o['hora'], $o['profesional_id']);
        if (isset($r['error'])) {
            $this->estado['paso'] = 'cambiar_horario';
            unset($this->estado['desde']);
            return 'No pude cambiarlo: ' . self::sinPunto((string) $r['error']) . '. ' . $this->ofrecerHorarios('', false);
        }
        $nuevo = $r['turno'];
        $this->limpiar(true);
        return 'Listo, tu turno ' . $nuevo['codigo'] . ' quedó para el ' . self::fechaCorta($nuevo['fecha']) . ' a las ' . self::horaCorta($nuevo['hora'])
            . ' con ' . $nuevo['profesional'] . '. Conserva el mismo código.';
    }

    private function listarTurnos(): string
    {
        $turnos = $this->agenda->misTurnos($this->convId)['turnos'] ?? [];
        if ($turnos === []) {
            return 'No tenés turnos pendientes reservados desde este chat. ¿Te doy uno?';
        }
        $lineas = [];
        foreach ($turnos as $tu) {
            $lineas[] = '- ' . $tu['codigo'] . ': ' . $tu['servicio'] . ' con ' . $tu['profesional'] . ', ' . self::fechaCorta($tu['fecha']) . ' a las ' . self::horaCorta($tu['hora']);
        }
        return 'Estos son tus turnos:' . "\n" . implode("\n", $lineas) . "\n" . '¿Querés cambiar o cancelar alguno?';
    }

    // ------------------------------------------------------------------ información

    /** Respuestas sobre el centro. Null si el mensaje no pregunta nada conocido. */
    private function informacion(string $t): ?string
    {
        $c = $this->centro;
        $libre = (string) ($this->estado['paso'] ?? '') === '';
        $partes = [];
        if (preg_match('/\b(obras? sociales?|prepagas?|cobertura|osep|osde|swiss|galeno|sancor|pami|ioma|medife|omint|aceptan)\b/', $t)) {
            $partes[] = $this->respuestaCobertura($t);
        }
        if (preg_match('/\b(precio|precios|cuesta|cuestan|cuanto sale|cuanto es|valor|costo|arancel|cobran|particular)\b/', $t)) {
            $partes[] = (string) $c['precio_particular'] . ' Con obra social depende de tu plan.';
        }
        if (preg_match('/\b(horario|horarios|abren|abierto|cierran|a que hora|hasta que hora|hora de atencion|que dias atienden)\b/', $t) && !preg_match('/\bturno/', $t)) {
            $h = [];
            foreach ($c['horario_atencion'] as $dias => $rango) {
                $h[] = $dias . ' ' . $rango;
            }
            $partes[] = 'Atendemos ' . self::lista($h) . '.';
        }
        if (preg_match('/\b(direccion|donde|ubicad|ubicacion|como llego|telefono|llamar|contacto|whatsapp)\b/', $t)) {
            $partes[] = 'Estamos en ' . $c['direccion'] . '. El teléfono de recepción es ' . $c['telefono_recepcion'] . '.';
        }
        if (preg_match('/\b(servicios?|que hacen|que ofrecen|especialidad|especialidades|tratamientos?|que atienden)\b/', $t)) {
            $s = [];
            foreach ($c['servicios'] as $sv) {
                $s[] = $sv['nombre'] . ' (' . $sv['duracion_min'] . ' min)';
            }
            $partes[] = 'Ofrecemos ' . self::lista($s) . '.';
        }
        if (preg_match('/\b(profesionales?|kinesiolog[oa]s?|quien atiende|quienes atienden|medicos?|doctor|doctora|licenciad[oa]s?|equipo|fonoaudiolog[oa])\b/', $t)) {
            $p = [];
            foreach ($c['profesionales'] as $pr) {
                $servs = array_map(fn (string $id): string => mb_strtolower($this->servicioPorId($id)['nombre']), $pr['servicios']);
                $dias = array_map(static fn (string $d): string => self::DIAS_LARGOS[array_search($d, self::DIAS_CORTOS, true)], array_keys($pr['agenda']));
                $p[] = $pr['nombre'] . ': ' . self::lista($servs) . ' (' . self::lista($dias) . ')';
            }
            $partes[] = "Nuestro equipo:\n" . implode("\n", $p);
        }
        if (preg_match('/\b(orden|ordenes|receta|derivacion)\b/', $t)) {
            $con = array_column(array_filter($c['servicios'], static fn (array $s): bool => !empty($s['requiere_orden'])), 'nombre');
            $partes[] = 'Piden orden médica: ' . self::lista($con) . '. La evaluación inicial y RPG no la necesitan.';
        }
        if (preg_match('/\b(politica|politicas|cancelacion|anticipacion|que traer|que llevo|que tengo que llevar|llevar|ropa)\b/', $t)) {
            $partes[] = implode(' ', $c['politicas']);
        }
        if (preg_match(self::PIDE_PERSONA, $t)) {
            $partes[] = Prompt::derivaARecepcion()
                ? 'En el centro real, acá te paso con recepción y te responden por este mismo chat. En esta demo podés llamar al ' . $c['telefono_recepcion'] . ' (número de ejemplo).'
                : 'Por este chat no puedo pasarte con una persona, pero podés llamar al ' . $c['telefono_recepcion'] . (empty($c['es_demo']) ? '' : ' (número de ejemplo)') . ' en el horario de atención.';
        }
        $partes = array_values(array_filter($partes));
        if ($partes !== []) {
            $texto = implode("\n\n", $partes);
            if ($libre) {
                $this->estado['oferta'] = true;
                return $texto . "\n\n¿Querés que te dé un turno?";
            }
            return $texto;
        }
        if (!$libre) {
            return null;
        }
        if ($this->detectarServicio($t) !== null || preg_match('/\b(me duele|dolor|lesion|operaron|cirugia|rodilla|espalda|hombro|tobillo|cintura|cuello|contractura|esguince|fractura)\b/', $t)) {
            $this->estado['paso'] = 'reservar_servicio';
            $servicio = $this->detectarServicio($t);
            $base = 'No puedo darte un diagnóstico por acá; eso lo define el profesional. ';
            if ($servicio !== null && !preg_match('/\b(me duele|dolor|lesion)\b/', $t)) {
                $this->estado['servicio'] = $servicio;
                return 'Sí, tenemos ' . $this->servicioPorId($servicio)['nombre'] . '. ' . $this->ofrecerHorarios($t);
            }
            $this->estado['servicio'] = 'eval';
            return $base . 'Lo mejor es empezar con una evaluación inicial. ' . $this->ofrecerHorarios($t);
        }
        if (preg_match('/^(hola|buenas|buen dia|buenos dias|buenas tardes|buenas noches|que tal|hey|holis)\b/', $t)) {
            return '¡Hola! ' . $this->menu();
        }
        if (preg_match('/\b(gracias|genial|perfecto|barbaro|joya|listo|ok|dale)\b/', $t) && mb_strlen($t) < 30) {
            return '¡De nada! Si necesitás algo más, escribime.';
        }
        if (preg_match('/\b(chau|adios|hasta luego|nos vemos)\b/', $t)) {
            return '¡Hasta luego! Que tengas un buen día.';
        }
        return null;
    }

    private function respuestaCobertura(string $t): string
    {
        $os = $this->centro['obras_sociales'];
        foreach ($os as $nombre) {
            if (str_contains($t, self::normalizar($nombre))) {
                return 'Sí, atendemos ' . $nombre . '. También ' . self::lista(array_values(array_diff($os, [$nombre]))) . ', y particular.';
            }
        }
        if (preg_match('/\b(ioma|medife|omint|osprera|ospe|osecac|accord|prevencion)\b/', $t, $m)) {
            return 'Con ' . strtoupper($m[1]) . ' no trabajamos por ahora. Atendemos ' . self::lista($os) . ', y también particular.';
        }
        return 'Trabajamos con ' . self::lista($os) . '. También atendemos particular.';
    }

    private function menu(): string
    {
        return 'Puedo darte un turno, cambiarlo o cancelarlo, y contarte sobre servicios, profesionales, horarios, obras sociales y precios. ¿Qué necesitás?';
    }

    private function noEntendi(): string
    {
        $paso = (string) ($this->estado['paso'] ?? '');
        if ($paso !== '') {
            return 'Perdón, no te entendí. Si querés empezar de nuevo, escribí "salir".';
        }
        return 'Perdón, no te entendí bien. ' . $this->menu();
    }

    /** Si el mensaje pregunta algo del centro en medio de un paso, lo responde y repite la pregunta. */
    private function conInfo(string $t, string $pregunta): string
    {
        $info = $this->informacion($t);
        return $info === null ? $pregunta : $info . "\n\n" . $pregunta;
    }

    // ------------------------------------------------------------------ detección

    private function intencionAccion(string $t): ?string
    {
        if (preg_match('/\b(cancelar|cancela|cancelo|anular|anula|dar de baja|no voy a poder ir|no puedo ir)\b/', $t)) {
            return 'cancelar';
        }
        if (preg_match('/\b(cambiar|cambio|cambia|reprogramar|reprograma|mover|pasar|postergar|adelantar)\b.*\bturno|\bturno\b.*\b(cambiar|mover|reprogramar|pasar)\b|^(cambiar|reprogramar)\b/', $t)) {
            return 'cambiar';
        }
        if (preg_match('/\b(mis turnos|que turnos? tengo|tengo turno|mi turno|ver turnos?)\b/', $t)) {
            return 'ver';
        }
        if (preg_match('/\b(turno|turnos|reservar|reserva|agendar|sacar|cita|consulta para|quiero ir|me anoto|anotarme)\b/', $t)) {
            return 'reservar';
        }
        return null;
    }

    private function esUrgencia(string $t): bool
    {
        return (bool) preg_match('/\b(dolor (fuerte )?(en el|de) pecho|falta de aire|no puedo respirar|me ahogo|desmay|sangr|perdi (la )?fuerza|no puedo hablar|golpe fuerte|convulsi|infarto|urgencia|emergencia)/', $t);
    }

    private function detectarServicio(string $t): ?string
    {
        $mapa = [
            'eval' => '/\b(evaluacion|primera (vez|consulta)|consulta inicial|evaluar)\b/',
            'rpg' => '/\b(rpg|postura|postural)\b/',
            'neuro' => '/\b(neuro|neurologica|acv|parkinson|esclerosis|neurologico)\b/',
            'to' => '/\b(terapia ocupacional|ocupacional)\b/',
            'fono' => '/\b(fono|fonoaudiologia|fonoaudiologo|fonoaudiologa|habla|voz|deglucion|tartamud)/',
            'kinesio' => '/\b(kine|kinesio|kinesiologia|kinesiologo|kinesiologa|fisio|fisioterapia|rehabilitacion|traumatolog|deportiva|postquirurgic|post quirurgic)/',
        ];
        foreach ($mapa as $id => $patron) {
            if (preg_match($patron, $t) && $this->servicioPorId($id) !== null) {
                return $id;
            }
        }
        return null;
    }

    private function detectarProfesional(string $t): ?string
    {
        foreach ($this->centro['profesionales'] as $p) {
            $apellido = self::normalizar((string) $p['id']);
            $partes = explode(' ', self::normalizar((string) $p['nombre']));
            if (preg_match('/\b' . preg_quote($apellido, '/') . '\b/', $t) || preg_match('/\b' . preg_quote(end($partes), '/') . '\b/', $t)) {
                return (string) $p['id'];
            }
        }
        return null;
    }

    /** Fecha AAAA-MM-DD desde la que buscar, según lo que escribió la persona. */
    private function detectarDia(string $t): ?string
    {
        $hoy = $this->agenda->ahora()->setTime(0, 0);
        if (preg_match('/\b(\d{1,2})\/(\d{1,2})\b/', $t, $m)) {
            $anio = (int) $hoy->format('Y');
            $d = DateTimeImmutable::createFromFormat('!Y-n-j', "$anio-{$m[2]}-{$m[1]}");
            if ($d && $d < $hoy) {
                $d = $d->modify('+1 year');
            }
            return $d ? $d->format('Y-m-d') : null;
        }
        if (preg_match('/\bpasado manana\b/', $t)) {
            return $hoy->modify('+2 days')->format('Y-m-d');
        }
        if (preg_match('/\b(para|el|hasta) manana\b|^manana\b|\bmanana (a|por|temprano|tarde)\b/', $t) && !preg_match('/\b(por|a|de|en) la manana\b/', $t)) {
            return $hoy->modify('+1 day')->format('Y-m-d');
        }
        if (preg_match('/\bhoy\b/', $t)) {
            return $hoy->format('Y-m-d');
        }
        if (preg_match('/\bproxima semana|semana que viene\b/', $t)) {
            return $hoy->modify('next monday')->format('Y-m-d');
        }
        $semana = self::diaDeSemana($t);
        $numero = $this->numeroDeDia($t);
        if ($numero !== null) {
            for ($i = 0; $i <= Agenda::HORIZONTE_DIAS; $i++) {
                $d = $hoy->modify("+$i days");
                if ((int) $d->format('j') === $numero && ($semana === null || (int) $d->format('w') === $semana)) {
                    return $d->format('Y-m-d');
                }
            }
        }
        if ($semana === null) {
            return null;
        }
        $diff = ($semana - (int) $hoy->format('w') + 7) % 7;
        return $hoy->modify("+$diff days")->format('Y-m-d');
    }

    /** Día de la semana nombrado (0 = domingo), o null. */
    private static function diaDeSemana(string $t): ?int
    {
        return preg_match('/\b(' . implode('|', self::DIAS_SEMANA) . ')\b/', $t, $m) ? (int) array_search($m[1], self::DIAS_SEMANA, true) : null;
    }

    /** Número de día en "martes 29" o "el 29". "El 2" es la opción 2 si hay una lista que llega hasta ahí. */
    private function numeroDeDia(string $t): ?int
    {
        $fin = '(\d{1,2})\b(?![:\/]|\s*(?:hs|h|horas)\b)';
        if (preg_match('/\b(?:' . implode('|', self::DIAS_SEMANA) . ') ' . $fin . '/', $t, $m)) {
            $n = (int) $m[1];
        } elseif (preg_match('/\bel ' . $fin . '/', $t, $m) && (int) $m[1] > count($this->estado['opciones'] ?? [])) {
            $n = (int) $m[1];
        } else {
            return null;
        }
        return $n >= 1 && $n <= 31 ? $n : null;
    }

    /**
     * Horas HH:MM que puede querer decir el mensaje, de menor a mayor. "A las 14:45" da una;
     * "a las 3" da 03:00 y 15:00, salvo que aclare mañana o tarde.
     */
    private static function horasPedidas(string $t): array
    {
        if (!preg_match('/\b(\d{1,2}):(\d{2})\b/', $t, $m) && !preg_match('/\b(\d{1,2})\s*(?:hs|h|horas)\b/', $t, $m)
            && !preg_match('/\b(?:las|a la) (\d{1,2})\b(?: (\d{2})\b)?/', $t, $m)) {
            return [];
        }
        $min = (int) $m[1] * 60 + (int) ($m[2] ?? 0);
        if (preg_match('/\d (?:(?:hs|h|horas) )?(y media|y cuarto|menos cuarto)\b/', $t, $x)) {
            $min += ['y media' => 30, 'y cuarto' => 15, 'menos cuarto' => -15][$x[1]];
        }
        if ((int) $m[1] > 23 || (int) ($m[2] ?? 0) > 59 || $min < 0) {
            return [];
        }
        $posibles = match (true) {
            $min >= 720 => [$min],
            (bool) preg_match('/\b(tarde|noche|pm)\b/', $t) => [$min + 720],
            (bool) preg_match('/\b(de|por|a|en) la manana\b|\bam\b/', $t) => [$min],
            default => [$min, $min + 720],
        };
        return array_map(static fn (int $x): string => sprintf('%02d:%02d', intdiv($x, 60), $x % 60), $posibles);
    }

    /** Hasta $max horas: las primeras o, si hay una preferida, las más cercanas a ella. */
    private static function masCercanas(array $horas, ?string $preferida, int $max): array
    {
        if ($preferida !== null) {
            $minutos = static fn (string $h): int => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2);
            usort($horas, static fn (string $a, string $b): int => abs($minutos($a) - $minutos($preferida)) <=> abs($minutos($b) - $minutos($preferida)));
        }
        return array_slice($horas, 0, $max);
    }

    private function detectarCobertura(string $t, string $original): ?string
    {
        foreach ($this->centro['obras_sociales'] as $nombre) {
            if (str_contains($t, self::normalizar($nombre))) {
                return $nombre;
            }
        }
        if (preg_match('/\b(particular|no tengo|ninguna|sin obra social)\b/', $t)) {
            return 'particular';
        }
        $limpio = trim((string) preg_replace('/^(tengo|es|con|uso|de)\s+/iu', '', trim($original)));
        return ($limpio !== '' && mb_strlen($limpio) <= 40 && !preg_match('/\?/', $limpio)) ? mb_substr($limpio, 0, 60) : null;
    }

    private function porNumero(string $t, array $valores): ?string
    {
        if (preg_match('/^\D*(\d{1,2})\D*$/', $t, $m) && (int) $m[1] >= 1 && (int) $m[1] <= count($valores)) {
            return (string) $valores[(int) $m[1] - 1];
        }
        return null;
    }

    private static function esSi(string $t): bool
    {
        return (bool) preg_match('/^(si|sii+|dale|ok|okey|okay|confirmo|confirmado|de una|perfecto|listo|bueno|claro|correcto|va|genial|joya|por favor|reserva|reservalo|hacelo|cancelalo|cambialo)\b/', $t);
    }

    private static function esNo(string $t): bool
    {
        return (bool) preg_match('/^(no|nop|nah|mejor no|todavia no|espera|para)\b/', $t);
    }

    // ------------------------------------------------------------------ datos y formato

    private function servicioPorId(string $id): ?array
    {
        foreach ($this->centro['servicios'] as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    private function servicioIdPorNombre(string $nombre): string
    {
        foreach ($this->centro['servicios'] as $s) {
            if ($s['nombre'] === $nombre) {
                return (string) $s['id'];
            }
        }
        return 'eval';
    }

    private function profesionalPorId(string $id): ?array
    {
        foreach ($this->centro['profesionales'] as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    public static function normalizar(string $texto): string
    {
        $t = mb_strtolower($texto, 'UTF-8');
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', '¿' => ' ', '¡' => ' ']);
        $t = (string) preg_replace('/\b(\d{1,2})\.(\d{2})\b/', '$1:$2', $t);   // 14.45 → 14:45
        $t = (string) preg_replace('/[^a-z0-9:\/\- ]+/', ' ', $t);
        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    private static function fechaCorta(string $fecha): string
    {
        $d = new DateTimeImmutable($fecha);
        return self::DIAS_LARGOS[(int) $d->format('w')] . ' ' . $d->format('j/n');
    }

    private static function horaCorta(string $hora): string
    {
        return ltrim(substr($hora, 0, 2), '0') . substr($hora, 2, 3);
    }

    private static function lista(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) {
            return (string) ($items[0] ?? '');
        }
        $ultimo = array_pop($items);
        return implode(', ', $items) . ' y ' . $ultimo;
    }

    private static function sinPunto(string $texto): string
    {
        $texto = rtrim($texto, '. ');
        return mb_strtolower(mb_substr($texto, 0, 1)) . mb_substr($texto, 1);
    }

    // ------------------------------------------------------------------ estado

    private function limpiar(bool $conservarPaciente = false): void
    {
        $guardar = ['aviso' => $this->estado['aviso'] ?? false];
        if ($conservarPaciente) {
            foreach (['nombre', 'telefono', 'cobertura', 'paciente'] as $k) {
                if (isset($this->estado[$k])) {
                    $guardar[$k] = $this->estado[$k];
                }
            }
        }
        $this->estado = $guardar;
    }

    private function archivo(): string
    {
        return BOT_RAIZ . '/data/respaldo/' . $this->convId . '.json';
    }

    private function leerEstado(): array
    {
        $f = $this->archivo();
        if (!is_file($f)) {
            return [];
        }
        $datos = json_decode((string) file_get_contents($f), true);
        return is_array($datos) ? $datos : [];
    }

    private function guardarEstado(): void
    {
        $dir = dirname($this->archivo());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->archivo(), json_encode($this->estado, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}
