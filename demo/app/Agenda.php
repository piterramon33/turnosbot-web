<?php
declare(strict_types=1);

/**
 * Motor de agenda. Todas las reglas duras viven acá y no en el prompt:
 * horarios de cada profesional, feriados, anticipación, superposiciones.
 *
 * Cada turno ocupa casilleros de 15 minutos en la tabla `ocupacion`, cuya
 * clave primaria (profesional, inicio) hace imposible el turno duplicado
 * aunque dos personas reserven en el mismo instante.
 */
final class Agenda
{
    public const PASO = 15;               // minutos de cada casillero
    public const ANTICIPACION_MIN = 30;   // no se ofrecen turnos que empiecen antes
    public const HORIZONTE_DIAS = 60;
    public const MAX_TURNOS_ACTIVOS = 25;
    public const MAX_SERIE = 20;

    private const DIAS = ['dom', 'lun', 'mar', 'mie', 'jue', 'vie', 'sab'];
    private const DIAS_LARGOS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    private static ?self $instancia = null;

    /** @var callable(): DateTimeImmutable */
    private $reloj;

    public function __construct(private readonly PDO $db, private readonly array $centro, ?callable $reloj = null)
    {
        $this->reloj = $reloj ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now');
    }

    public static function instancia(): self
    {
        return self::$instancia ??= new self(Db::pdo(), Prompt::centro());
    }

    public function ahora(): DateTimeImmutable
    {
        return ($this->reloj)();
    }

    // ------------------------------------------------------------------ consultas

    /** Próximos horarios libres de un servicio, agrupados por día y profesional. */
    public function disponibilidad(string $servicioId, ?string $desde = null, ?string $profId = null, string $franja = 'cualquiera', ?string $horaPreferida = null): array
    {
        return $this->intentar(function () use ($servicioId, $desde, $profId, $franja, $horaPreferida): array {
            $servicio = $this->servicio($servicioId);
            $profesionales = $this->profesionalesDe($servicioId);
            if ($profId !== null && $profId !== '') {
                $elegido = $this->profesional($profId);
                if (!in_array($servicioId, $elegido['servicios'], true)) {
                    throw new AgendaError("{$elegido['nombre']} no atiende {$servicio['nombre']}.", ['profesionales_del_servicio' => array_column($profesionales, 'nombre', 'id')]);
                }
                $profesionales = [$elegido];
            }
            $hoy = $this->ahora()->setTime(0, 0);
            $limite = $hoy->modify('+' . self::HORIZONTE_DIAS . ' days');
            $dia = $hoy;
            if ($desde !== null && $desde !== '') {
                $pedido = $this->fecha($desde);
                if ($pedido > $limite) {
                    throw new AgendaError('Solo se dan turnos hasta ' . self::HORIZONTE_DIAS . ' días hacia adelante.');
                }
                $dia = max($pedido, $hoy);
            }
            if ($horaPreferida !== null && $horaPreferida !== '' && !self::horaValida($horaPreferida)) {
                $horaPreferida = null;
            }

            $dias = [];
            $diasConTurnos = 0;
            for (; $dia <= $limite && $diasConTurnos < 3; $dia = $dia->modify('+1 day')) {
                $hubo = false;
                foreach ($profesionales as $prof) {
                    $horas = self::filtrarFranja($this->horasLibres($dia, $servicio, $prof), $franja);
                    if ($horas === []) {
                        continue;
                    }
                    $hubo = true;
                    $dias[] = [
                        'fecha' => $dia->format('Y-m-d'),
                        'dia' => self::DIAS_LARGOS[(int) $dia->format('w')],
                        'profesional_id' => $prof['id'],
                        'profesional' => $prof['nombre'],
                        'horas' => self::elegir($horas, $horaPreferida, 5),
                        'total_libres' => count($horas),
                    ];
                }
                $diasConTurnos += $hubo ? 1 : 0;
            }
            $respuesta = [
                'servicio' => $servicio['nombre'],
                'duracion_min' => $servicio['duracion_min'],
                'requiere_orden_medica' => (bool) $servicio['requiere_orden'],
                'dias' => $dias,
            ];
            if ($dias === []) {
                $respuesta['aviso'] = 'No hay horarios libres con esos filtros en los próximos ' . self::HORIZONTE_DIAS . ' días.';
            }
            return $respuesta;
        });
    }

    /** Turnos futuros reservados desde esta conversación. */
    public function misTurnos(int $convId): array
    {
        $s = $this->db->prepare("SELECT id FROM turnos WHERE conversacion_id = ? AND estado = 'reservado' AND inicio >= ? ORDER BY inicio LIMIT 30");
        $s->execute([$convId, $this->ahora()->format('Y-m-d H:i')]);
        return ['turnos' => array_map(fn (int|string $id): array => $this->resumen((int) $id), $s->fetchAll(PDO::FETCH_COLUMN))];
    }

    // ------------------------------------------------------------------ acciones

    public function reservar(int $convId, string $servicioId, string $profId, string $fecha, string $hora, string $nombre, string $telefono, string $cobertura): array
    {
        return $this->intentar(function () use ($convId, $servicioId, $profId, $fecha, $hora, $nombre, $telefono, $cobertura): array {
            [$servicio, $prof, $dia] = $this->lugar($servicioId, $profId, $fecha, $hora);
            $paciente = self::datosPaciente($nombre, $telefono, $cobertura);
            $this->verificarCupo($convId, 1);
            $id = $this->conChoque($dia, $servicio, $prof, $hora, fn (): int => $this->transaccion(
                fn (): int => $this->insertarTurno($convId, $this->guardarPaciente($convId, $paciente), $servicio, $prof, $dia, $hora, null)
            ));
            return ['ok' => true, 'turno' => $this->resumen($id)];
        });
    }

    public function cancelar(int $convId, string $codigo): array
    {
        return $this->intentar(function () use ($convId, $codigo): array {
            $turno = $this->turnoPropio($convId, $codigo);
            $this->transaccion(function () use ($turno): void {
                $this->db->prepare("UPDATE turnos SET estado = 'cancelado', cancelado = ? WHERE id = ?")->execute([Db::ahora(), $turno['id']]);
                $this->db->prepare('DELETE FROM ocupacion WHERE turno_id = ?')->execute([$turno['id']]);
            });
            $respuesta = ['ok' => true, 'cancelado' => $this->resumen((int) $turno['id'])];
            if ($turno['inicio'] < $this->ahora()->modify('+24 hours')->format('Y-m-d H:i')) {
                $respuesta['aviso'] = 'Se canceló con menos de 24 horas de anticipación.';
            }
            return $respuesta;
        });
    }

    /** Mueve un turno a otro día u hora (y opcionalmente a otro profesional) sin perder el anterior si falla. */
    public function reprogramar(int $convId, string $codigo, string $fecha, string $hora, ?string $profId = null): array
    {
        return $this->intentar(function () use ($convId, $codigo, $fecha, $hora, $profId): array {
            $turno = $this->turnoPropio($convId, $codigo);
            $id = (int) $turno['id'];
            $nuevoProf = ($profId !== null && $profId !== '') ? $profId : $turno['profesional_id'];
            [$servicio, $prof, $dia] = $this->lugar($turno['servicio_id'], $nuevoProf, $fecha, $hora, $id);
            [$inicio, $fin] = self::rango($dia, $hora, (int) $servicio['duracion_min']);
            $this->verificarPacienteLibre((int) $turno['paciente_id'], $inicio, $fin, $id);
            $this->conChoque($dia, $servicio, $prof, $hora, fn () => $this->transaccion(function () use ($id, $servicio, $prof, $dia, $hora, $inicio, $fin): void {
                $this->db->prepare('DELETE FROM ocupacion WHERE turno_id = ?')->execute([$id]);
                $this->db->prepare('UPDATE turnos SET profesional_id = ?, inicio = ?, fin = ? WHERE id = ?')->execute([$prof['id'], $inicio, $fin, $id]);
                $this->ocupar($id, $prof['id'], $dia, $hora, (int) $servicio['duracion_min']);
            }));
            return ['ok' => true, 'turno' => $this->resumen($id)];
        });
    }

    /** Simula una serie de sesiones (misma hora, ciertos días de la semana) sin reservar nada. */
    public function proponerSerie(string $servicioId, string $profId, string $fechaInicio, string $hora, array $dias, int $cantidad): array
    {
        return $this->intentar(function () use ($servicioId, $profId, $fechaInicio, $hora, $dias, $cantidad): array {
            $servicio = $this->servicio($servicioId);
            $prof = $this->profesional($profId);
            if (!in_array($servicioId, $prof['servicios'], true)) {
                throw new AgendaError("{$prof['nombre']} no atiende {$servicio['nombre']}.");
            }
            if (!self::horaValida($hora)) {
                throw new AgendaError('La hora tiene que tener formato HH:MM de 24 horas.');
            }
            if ($cantidad < 2 || $cantidad > self::MAX_SERIE) {
                throw new AgendaError('Una serie tiene entre 2 y ' . self::MAX_SERIE . ' sesiones.');
            }
            $dias = array_values(array_unique(array_intersect(array_map('strval', $dias), self::DIAS)));
            if ($dias === []) {
                throw new AgendaError('Indicá los días de la semana: lun, mar, mie, jue, vie o sab.');
            }
            $noAtiende = array_diff($dias, array_keys($prof['agenda']));
            if ($noAtiende !== []) {
                throw new AgendaError("{$prof['nombre']} no atiende esos días: " . implode(', ', $noAtiende) . '.', ['dias_que_atiende' => array_keys($prof['agenda'])]);
            }
            $hoy = $this->ahora()->setTime(0, 0);
            $limite = $hoy->modify('+' . self::HORIZONTE_DIAS . ' days');
            $dia = max($this->fecha($fechaInicio), $hoy);

            $sesiones = [];
            $feriados = [];
            $todasLibres = true;
            for (; $dia <= $limite && count($sesiones) < $cantidad; $dia = $dia->modify('+1 day')) {
                if (!in_array(self::DIAS[(int) $dia->format('w')], $dias, true)) {
                    continue;
                }
                if ($this->esFeriado($dia)) {
                    $feriados[] = $dia->format('Y-m-d');
                    continue;
                }
                $libres = $this->horasLibres($dia, $servicio, $prof);
                $sesion = ['fecha' => $dia->format('Y-m-d'), 'dia' => self::DIAS_LARGOS[(int) $dia->format('w')], 'hora' => $hora];
                if (in_array($hora, $libres, true)) {
                    $sesion['estado'] = 'libre';
                } else {
                    $todasLibres = false;
                    $sesion['estado'] = 'no disponible';
                    $sesion['otras_horas'] = self::elegir($libres, $hora, 3);
                }
                $sesiones[] = $sesion;
            }
            $respuesta = [
                'servicio' => $servicio['nombre'],
                'profesional' => $prof['nombre'],
                'sesiones' => $sesiones,
                'todas_libres' => $todasLibres && count($sesiones) === $cantidad,
            ];
            if ($feriados !== []) {
                $respuesta['salteadas_por_feriado'] = $feriados;
            }
            if (count($sesiones) < $cantidad) {
                $respuesta['aviso'] = 'Solo entran ' . count($sesiones) . ' sesiones dentro de los próximos ' . self::HORIZONTE_DIAS . ' días.';
            }
            return $respuesta;
        });
    }

    /** Reserva varias sesiones juntas: o entran todas o no se reserva ninguna. */
    public function reservarSerie(int $convId, string $servicioId, string $profId, array $sesiones, string $nombre, string $telefono, string $cobertura): array
    {
        return $this->intentar(function () use ($convId, $servicioId, $profId, $sesiones, $nombre, $telefono, $cobertura): array {
            if (count($sesiones) < 2 || count($sesiones) > self::MAX_SERIE) {
                throw new AgendaError('Una serie tiene entre 2 y ' . self::MAX_SERIE . ' sesiones.');
            }
            $paciente = self::datosPaciente($nombre, $telefono, $cobertura);
            $this->verificarCupo($convId, count($sesiones));
            $lugares = [];
            foreach ($sesiones as $s) {
                $fecha = (string) ($s['fecha'] ?? '');
                $hora = (string) ($s['hora'] ?? '');
                try {
                    $lugares[] = [...$this->lugar($servicioId, $profId, $fecha, $hora), $hora];
                } catch (AgendaError $e) {
                    throw new AgendaError("No se reservó ninguna sesión. Problema con $fecha $hora: " . $e->getMessage(), $e->extra);
                }
            }
            $serie = 'S' . random_int(10000, 99999);
            try {
                $ids = $this->transaccion(function () use ($convId, $paciente, $lugares, $serie): array {
                    $pacienteId = $this->guardarPaciente($convId, $paciente);
                    $ids = [];
                    foreach ($lugares as [$servicio, $prof, $dia, $hora]) {
                        $ids[] = $this->insertarTurno($convId, $pacienteId, $servicio, $prof, $dia, $hora, $serie);
                    }
                    return $ids;
                });
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                throw new AgendaError('No se reservó ninguna sesión: alguno de los horarios se acaba de ocupar o está repetido. Volvé a proponer la serie.');
            }
            return ['ok' => true, 'serie' => $serie, 'turnos' => array_map(fn (int $id): array => $this->resumen($id), $ids)];
        });
    }

    // ------------------------------------------------------------------ reglas

    /**
     * Horas de inicio posibles de un servicio con un profesional en un día.
     * Los turnos se encadenan uno detrás de otro desde el inicio de cada bloque
     * y, si hay algo reservado, a continuación de lo reservado.
     */
    public function horasLibres(DateTimeImmutable $dia, array $servicio, array $prof, ?int $excluirTurno = null): array
    {
        if ($this->diaCerrado($dia, $prof) !== null) {
            return [];
        }
        $fecha = $dia->format('Y-m-d');
        $bloques = $prof['agenda'][self::DIAS[(int) $dia->format('w')]];
        $minimo = $this->ahora()->modify('+' . self::ANTICIPACION_MIN . ' minutes')->format('Y-m-d H:i');
        $ocupados = $this->ocupados($prof['id'], $fecha, $excluirTurno);
        $duracion = (int) $servicio['duracion_min'];

        $libres = [];
        foreach ($bloques as [$desde, $hasta]) {
            $t = self::minutos($desde);
            $fin = self::minutos($hasta);
            while ($t + $duracion <= $fin) {
                $choque = null;
                for ($c = $t; $c < $t + $duracion; $c += self::PASO) {
                    if (isset($ocupados[self::hhmm($c)])) {
                        $choque = $c;
                    }
                }
                if ($choque !== null) {
                    $t = $choque + self::PASO;
                    continue;
                }
                if ($fecha . ' ' . self::hhmm($t) >= $minimo) {
                    $libres[] = self::hhmm($t);
                }
                $t += $duracion;
            }
        }
        return $libres;
    }

    /** Devuelve por qué no se puede dar turno ese día con ese profesional, o null si se puede. */
    private function diaCerrado(DateTimeImmutable $dia, array $prof): ?string
    {
        $hoy = $this->ahora()->setTime(0, 0);
        if ($dia < $hoy) {
            return 'Esa fecha ya pasó.';
        }
        if ($dia > $hoy->modify('+' . self::HORIZONTE_DIAS . ' days')) {
            return 'Solo se dan turnos hasta ' . self::HORIZONTE_DIAS . ' días hacia adelante.';
        }
        if ($this->esFeriado($dia)) {
            return 'Ese día es feriado y el centro está cerrado.';
        }
        $clave = self::DIAS[(int) $dia->format('w')];
        if (empty($prof['agenda'][$clave])) {
            return "{$prof['nombre']} no atiende los " . self::DIAS_LARGOS[(int) $dia->format('w')] . '. Atiende: ' . implode(', ', array_keys($prof['agenda'])) . '.';
        }
        return null;
    }

    /** Valida servicio, profesional, fecha y hora, y devuelve [servicio, profesional, día]. */
    private function lugar(string $servicioId, string $profId, string $fecha, string $hora, ?int $excluirTurno = null): array
    {
        $servicio = $this->servicio($servicioId);
        $prof = $this->profesional($profId);
        if (!in_array($servicioId, $prof['servicios'], true)) {
            throw new AgendaError("{$prof['nombre']} no atiende {$servicio['nombre']}.", ['profesionales_del_servicio' => array_column($this->profesionalesDe($servicioId), 'nombre', 'id')]);
        }
        $dia = $this->fecha($fecha);
        if (!self::horaValida($hora)) {
            throw new AgendaError('La hora tiene que tener formato HH:MM de 24 horas.');
        }
        $motivo = $this->diaCerrado($dia, $prof);
        if ($motivo !== null) {
            throw new AgendaError($motivo);
        }
        $libres = $this->horasLibres($dia, $servicio, $prof, $excluirTurno);
        if (!in_array($hora, $libres, true)) {
            throw new AgendaError("El $fecha a las $hora no está disponible con {$prof['nombre']}.", ['horas_libres_ese_dia' => self::elegir($libres, $hora, 5)]);
        }
        return [$servicio, $prof, $dia];
    }

    public function fueraDeHorario(DateTimeImmutable $momento): bool
    {
        $rango = $this->centro['recepcion'][self::DIAS[(int) $momento->format('w')]] ?? null;
        if ($rango === null || $this->esFeriado($momento)) {
            return true;
        }
        $hora = $momento->format('H:i');
        return $hora < $rango[0] || $hora >= $rango[1];
    }

    private function esFeriado(DateTimeImmutable $dia): bool
    {
        return in_array($dia->format('Y-m-d'), $this->centro['feriados'] ?? [], true);
    }

    private function verificarCupo(int $convId, int $nuevos): void
    {
        $s = $this->db->prepare("SELECT COUNT(*) FROM turnos WHERE conversacion_id = ? AND estado = 'reservado' AND inicio >= ?");
        $s->execute([$convId, $this->ahora()->format('Y-m-d H:i')]);
        if ((int) $s->fetchColumn() + $nuevos > self::MAX_TURNOS_ACTIVOS) {
            throw new AgendaError('Desde este chat no se pueden tener más de ' . self::MAX_TURNOS_ACTIVOS . ' turnos pendientes. Para más, hay que hablar con recepción.');
        }
    }

    private static function datosPaciente(string $nombre, string $telefono, string $cobertura): array
    {
        $nombre = trim((string) preg_replace('/\s+/u', ' ', $nombre));
        if (mb_strlen($nombre) < 5 || mb_strlen($nombre) > 80 || !str_contains($nombre, ' ') || !preg_match("/^\p{L}[\p{L} .'-]+$/u", $nombre)) {
            throw new AgendaError('Hace falta el nombre y apellido del paciente.');
        }
        $telefono = (string) preg_replace('/\D+/', '', $telefono);
        if (strlen($telefono) < 8 || strlen($telefono) > 15) {
            throw new AgendaError('El teléfono tiene que tener entre 8 y 15 dígitos, con código de área.');
        }
        $cobertura = mb_substr(trim($cobertura), 0, 60);
        if ($cobertura === '') {
            throw new AgendaError('Falta la cobertura: el nombre de la obra social o "particular".');
        }
        return ['nombre' => $nombre, 'telefono' => $telefono, 'cobertura' => $cobertura];
    }

    // ------------------------------------------------------------------ persistencia

    private function guardarPaciente(int $convId, array $p): int
    {
        $s = $this->db->prepare('SELECT id, nombre FROM pacientes WHERE conversacion_id = ?');
        $s->execute([$convId]);
        foreach ($s->fetchAll() as $fila) {
            if (mb_strtolower($fila['nombre']) === mb_strtolower($p['nombre'])) {
                $this->db->prepare('UPDATE pacientes SET telefono = ?, cobertura = ? WHERE id = ?')->execute([$p['telefono'], $p['cobertura'], $fila['id']]);
                return (int) $fila['id'];
            }
        }
        $this->db->prepare('INSERT INTO pacientes (conversacion_id, nombre, telefono, cobertura, creado) VALUES (?, ?, ?, ?, ?)')
            ->execute([$convId, $p['nombre'], $p['telefono'], $p['cobertura'], Db::ahora()]);
        return (int) $this->db->lastInsertId();
    }

    private function insertarTurno(int $convId, int $pacienteId, array $servicio, array $prof, DateTimeImmutable $dia, string $hora, ?string $serie): int
    {
        [$inicio, $fin] = self::rango($dia, $hora, (int) $servicio['duracion_min']);
        $this->verificarPacienteLibre($pacienteId, $inicio, $fin, 0);
        $this->db->prepare('INSERT INTO turnos (codigo, conversacion_id, paciente_id, servicio_id, profesional_id, inicio, fin, estado, serie_id, fuera_de_horario, creado)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->codigoNuevo(), $convId, $pacienteId, $servicio['id'], $prof['id'], $inicio, $fin, 'reservado', $serie,
                $this->fueraDeHorario($this->ahora()) ? 1 : 0, Db::ahora()]);
        $id = (int) $this->db->lastInsertId();
        $this->ocupar($id, $prof['id'], $dia, $hora, (int) $servicio['duracion_min']);
        return $id;
    }

    private function verificarPacienteLibre(int $pacienteId, string $inicio, string $fin, int $excluirTurno): void
    {
        $s = $this->db->prepare("SELECT COUNT(*) FROM turnos WHERE paciente_id = ? AND estado = 'reservado' AND inicio < ? AND fin > ? AND id <> ?");
        $s->execute([$pacienteId, $fin, $inicio, $excluirTurno]);
        if ((int) $s->fetchColumn() > 0) {
            throw new AgendaError('El paciente ya tiene otro turno que se superpone con ese horario.');
        }
    }

    private function ocupar(int $turnoId, string $profId, DateTimeImmutable $dia, string $hora, int $duracion): void
    {
        $s = $this->db->prepare('INSERT INTO ocupacion (profesional_id, inicio, turno_id) VALUES (?, ?, ?)');
        $desde = self::minutos($hora);
        for ($c = $desde; $c < $desde + $duracion; $c += self::PASO) {
            $s->execute([$profId, $dia->format('Y-m-d') . ' ' . self::hhmm($c), $turnoId]);
        }
    }

    /** @return array<string, true> casilleros ocupados del día, indexados por HH:MM */
    private function ocupados(string $profId, string $fecha, ?int $excluirTurno): array
    {
        $sql = 'SELECT inicio FROM ocupacion WHERE profesional_id = ? AND inicio >= ? AND inicio <= ?';
        $params = [$profId, "$fecha 00:00", "$fecha 23:59"];
        if ($excluirTurno !== null) {
            $sql .= ' AND turno_id <> ?';
            $params[] = $excluirTurno;
        }
        $s = $this->db->prepare($sql);
        $s->execute($params);
        $ocupados = [];
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $inicio) {
            $ocupados[substr((string) $inicio, 11, 5)] = true;
        }
        return $ocupados;
    }

    private function turnoPropio(int $convId, string $codigo): array
    {
        $s = $this->db->prepare("SELECT * FROM turnos WHERE codigo = ? AND conversacion_id = ? AND estado = 'reservado'");
        $s->execute([strtoupper(trim($codigo)), $convId]);
        $turno = $s->fetch();
        if (!$turno) {
            throw new AgendaError('No encontré un turno activo con ese código en esta conversación.');
        }
        if ($turno['inicio'] < $this->ahora()->format('Y-m-d H:i')) {
            throw new AgendaError('Ese turno ya pasó.');
        }
        return $turno;
    }

    private function resumen(int $id): array
    {
        $s = $this->db->prepare('SELECT t.*, p.nombre AS paciente FROM turnos t JOIN pacientes p ON p.id = t.paciente_id WHERE t.id = ?');
        $s->execute([$id]);
        $t = $s->fetch();
        $servicio = $this->servicio($t['servicio_id']);
        $dia = new DateTimeImmutable(substr($t['inicio'], 0, 10));
        return [
            'codigo' => $t['codigo'],
            'servicio' => $servicio['nombre'],
            'profesional' => $this->profesional($t['profesional_id'])['nombre'],
            'fecha' => substr($t['inicio'], 0, 10),
            'dia' => self::DIAS_LARGOS[(int) $dia->format('w')],
            'hora' => substr($t['inicio'], 11, 5),
            'duracion_min' => $servicio['duracion_min'],
            'paciente' => $t['paciente'],
            'requiere_orden_medica' => (bool) $servicio['requiere_orden'],
        ];
    }

    private function codigoNuevo(): string
    {
        $prefijo = strtoupper(substr((string) preg_replace('/[^a-z]/i', '', (string) ($this->centro['prefijo_codigo'] ?? 'T')), 0, 2) ?: 'T');
        $s = $this->db->prepare('SELECT COUNT(*) FROM turnos WHERE codigo = ?');
        do {
            $codigo = $prefijo . '-' . random_int(1000, 9999);
            $s->execute([$codigo]);
        } while ((int) $s->fetchColumn() > 0);
        return $codigo;
    }

    private function transaccion(callable $fn): mixed
    {
        // En SQLite, BEGIN IMMEDIATE hace que dos reservas simultáneas esperen su turno en vez de fallar.
        $sqlite = Db::esSqlite($this->db);
        $sqlite ? $this->db->exec('BEGIN IMMEDIATE') : $this->db->beginTransaction();
        try {
            $resultado = $fn();
            $sqlite ? $this->db->exec('COMMIT') : $this->db->commit();
            return $resultado;
        } catch (Throwable $e) {
            $sqlite ? $this->db->exec('ROLLBACK') : $this->db->rollBack();
            throw $e;
        }
    }

    /** Convierte el choque de clave única (otro reservó primero) en un error con alternativas. */
    private function conChoque(DateTimeImmutable $dia, array $servicio, array $prof, string $hora, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            throw new AgendaError('Ese horario se acaba de ocupar.', ['horas_libres_ese_dia' => self::elegir($this->horasLibres($dia, $servicio, $prof), $hora, 5)]);
        }
    }

    private function intentar(callable $fn): array
    {
        try {
            return $fn();
        } catch (AgendaError $e) {
            return ['error' => $e->getMessage()] + $e->extra;
        }
    }

    /** Problemas del archivo del centro que romperían la agenda. Vacío si está bien. */
    public static function problemasDeConfiguracion(array $centro): array
    {
        $problemas = [];
        $enGrilla = static fn (string $h): bool => self::horaValida($h) && self::minutos($h) % self::PASO === 0;
        $servicios = array_column($centro['servicios'] ?? [], 'id');
        foreach ($centro['servicios'] ?? [] as $s) {
            if ((int) ($s['duracion_min'] ?? 0) <= 0 || (int) $s['duracion_min'] % self::PASO !== 0) {
                $problemas[] = "El servicio {$s['id']} necesita una duración múltiplo de " . self::PASO . ' minutos.';
            }
        }
        foreach ($centro['profesionales'] ?? [] as $p) {
            foreach (array_diff($p['servicios'] ?? [], $servicios) as $falta) {
                $problemas[] = "{$p['id']} tiene un servicio que no existe: $falta.";
            }
            foreach ($p['agenda'] ?? [] as $dia => $bloques) {
                if (!in_array($dia, self::DIAS, true)) {
                    $problemas[] = "{$p['id']} tiene un día inválido en la agenda: $dia.";
                }
                foreach ($bloques as $b) {
                    if (count($b) !== 2 || !$enGrilla($b[0]) || !$enGrilla($b[1]) || $b[0] >= $b[1]) {
                        $problemas[] = "{$p['id']} tiene un bloque horario inválido el $dia.";
                    }
                }
            }
        }
        foreach (($centro['recepcion'] ?? []) as $dia => $r) {
            if (!in_array($dia, self::DIAS, true) || count($r) !== 2 || !self::horaValida($r[0]) || !self::horaValida($r[1])) {
                $problemas[] = "El horario de recepción del día $dia es inválido.";
            }
        }
        if (empty($centro['recepcion'])) {
            $problemas[] = 'Falta el horario de recepción (recepcion).';
        }
        if (!is_bool($centro['derivacion_recepcion'] ?? true)) {
            $problemas[] = 'derivacion_recepcion tiene que ser true o false, sin comillas.';
        }
        if (trim((string) ($centro['telefono_recepcion'] ?? '')) === '') {
            $problemas[] = 'Falta el teléfono de recepción (telefono_recepcion).';
        }
        return $problemas;
    }

    // ------------------------------------------------------------------ utilidades

    private function servicio(string $id): array
    {
        foreach ($this->centro['servicios'] as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        throw new AgendaError('Servicio desconocido.', ['servicios' => array_column($this->centro['servicios'], 'nombre', 'id')]);
    }

    private function profesional(string $id): array
    {
        foreach ($this->centro['profesionales'] as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        throw new AgendaError('Profesional desconocido.', ['profesionales' => array_column($this->centro['profesionales'], 'nombre', 'id')]);
    }

    private function profesionalesDe(string $servicioId): array
    {
        return array_values(array_filter($this->centro['profesionales'], static fn (array $p): bool => in_array($servicioId, $p['servicios'], true)));
    }

    private function fecha(string $texto): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $texto);
        if (!$d || $d->format('Y-m-d') !== $texto) {
            throw new AgendaError('La fecha tiene que tener formato AAAA-MM-DD y existir en el calendario.');
        }
        return $d;
    }

    private static function horaValida(string $hora): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora);
    }

    private static function minutos(string $hhmm): int
    {
        return (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
    }

    private static function hhmm(int $minutos): string
    {
        return sprintf('%02d:%02d', intdiv($minutos, 60), $minutos % 60);
    }

    /** @return array{0: string, 1: string} inicio y fin como 'Y-m-d H:i' */
    private static function rango(DateTimeImmutable $dia, string $hora, int $duracion): array
    {
        $f = $dia->format('Y-m-d');
        return ["$f $hora", $f . ' ' . self::hhmm(self::minutos($hora) + $duracion)];
    }

    private static function filtrarFranja(array $horas, string $franja): array
    {
        return match ($franja) {
            'mañana', 'manana' => array_values(array_filter($horas, static fn (string $h): bool => $h < '13:00')),
            'tarde' => array_values(array_filter($horas, static fn (string $h): bool => $h >= '13:00')),
            default => $horas,
        };
    }

    /** Hasta $max horas: las primeras del día o, si hay preferencia, las más cercanas a ella. */
    private static function elegir(array $horas, ?string $preferida, int $max): array
    {
        if ($preferida !== null && self::horaValida($preferida)) {
            $objetivo = self::minutos($preferida);
            usort($horas, static fn (string $a, string $b): int => abs(self::minutos($a) - $objetivo) <=> abs(self::minutos($b) - $objetivo));
        }
        $elegidas = array_slice($horas, 0, $max);
        sort($elegidas);
        return $elegidas;
    }
}
