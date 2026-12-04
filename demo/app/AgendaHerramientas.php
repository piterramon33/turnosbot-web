<?php
declare(strict_types=1);

/** Expone el motor de agenda como herramientas para el modelo. */
final class AgendaHerramientas
{
    public static function registrar(): void
    {
        $centro = Prompt::centro();
        $servicio = ['type' => 'string', 'enum' => array_column($centro['servicios'], 'id'), 'description' => 'Id del servicio.'];
        $profesional = ['type' => 'string', 'enum' => array_column($centro['profesionales'], 'id'), 'description' => 'Id del profesional.'];
        $fecha = ['type' => 'string', 'description' => 'Fecha en formato AAAA-MM-DD.'];
        $hora = ['type' => 'string', 'description' => 'Hora en formato HH:MM de 24 horas.'];
        $paciente = [
            'paciente_nombre' => ['type' => 'string', 'description' => 'Nombre y apellido del paciente, tal como lo escribió.'],
            'paciente_telefono' => ['type' => 'string', 'description' => 'Teléfono de contacto con código de área.'],
            'cobertura' => ['type' => 'string', 'description' => 'Obra social o prepaga, o "particular".'],
        ];
        $agenda = static fn (): Agenda => Agenda::instancia();
        $texto = static fn (array $a, string $k): string => trim((string) ($a[$k] ?? ''));

        Herramientas::registrar(
            'ver_disponibilidad',
            'Busca los próximos horarios libres de un servicio. Usala siempre antes de ofrecer un horario.',
            [
                'servicio_id' => $servicio,
                'desde' => ['type' => 'string', 'description' => 'Fecha AAAA-MM-DD desde la cual buscar. Si se omite, busca desde hoy.'],
                'profesional_id' => $profesional,
                'franja' => ['type' => 'string', 'enum' => ['mañana', 'tarde', 'cualquiera'], 'description' => 'Parte del día que prefiere el paciente.'],
                'hora_preferida' => ['type' => 'string', 'description' => 'Hora HH:MM que prefiere; se devuelven las más cercanas.'],
            ],
            ['servicio_id'],
            static fn (array $a): array => $agenda()->disponibilidad(
                $texto($a, 'servicio_id'), $texto($a, 'desde') ?: null, $texto($a, 'profesional_id') ?: null,
                $texto($a, 'franja') ?: 'cualquiera', $texto($a, 'hora_preferida') ?: null
            )
        );

        Herramientas::registrar(
            'reservar_turno',
            'Reserva un turno. Llamala solo cuando el paciente confirmó servicio, profesional, día y hora, y ya dio sus datos.',
            ['servicio_id' => $servicio, 'profesional_id' => $profesional, 'fecha' => $fecha, 'hora' => $hora] + $paciente,
            ['servicio_id', 'profesional_id', 'fecha', 'hora', 'paciente_nombre', 'paciente_telefono', 'cobertura'],
            static fn (array $a, array $ctx): array => $agenda()->reservar(
                (int) $ctx['conversacion_id'], $texto($a, 'servicio_id'), $texto($a, 'profesional_id'), $texto($a, 'fecha'), $texto($a, 'hora'),
                $texto($a, 'paciente_nombre'), $texto($a, 'paciente_telefono'), $texto($a, 'cobertura')
            )
        );

        Herramientas::registrar(
            'mis_turnos',
            'Lista los turnos pendientes reservados desde este chat, con sus códigos.',
            [],
            [],
            static fn (array $a, array $ctx): array => $agenda()->misTurnos((int) $ctx['conversacion_id'])
        );

        Herramientas::registrar(
            'cancelar_turno',
            'Cancela un turno de este chat por su código. Confirmá con el paciente antes de llamarla.',
            ['codigo' => ['type' => 'string', 'description' => 'Código del turno, por ejemplo K-1234.']],
            ['codigo'],
            static fn (array $a, array $ctx): array => $agenda()->cancelar((int) $ctx['conversacion_id'], $texto($a, 'codigo'))
        );

        Herramientas::registrar(
            'reprogramar_turno',
            'Cambia un turno de este chat a otro día u hora. El turno conserva su código.',
            [
                'codigo' => ['type' => 'string', 'description' => 'Código del turno a cambiar.'],
                'fecha' => $fecha,
                'hora' => $hora,
                'profesional_id' => $profesional,
            ],
            ['codigo', 'fecha', 'hora'],
            static fn (array $a, array $ctx): array => $agenda()->reprogramar(
                (int) $ctx['conversacion_id'], $texto($a, 'codigo'), $texto($a, 'fecha'), $texto($a, 'hora'), $texto($a, 'profesional_id') ?: null
            )
        );

        Herramientas::registrar(
            'proponer_serie',
            'Arma, sin reservar, un plan de varias sesiones a la misma hora en ciertos días de la semana. '
            . 'Usala cuando el paciente tiene una orden por varias sesiones.',
            [
                'servicio_id' => $servicio,
                'profesional_id' => $profesional,
                'fecha_inicio' => $fecha,
                'hora' => $hora,
                'dias' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['lun', 'mar', 'mie', 'jue', 'vie', 'sab']], 'description' => 'Días de la semana.'],
                'cantidad' => ['type' => 'integer', 'description' => 'Cantidad de sesiones, de 2 a ' . Agenda::MAX_SERIE . '.'],
            ],
            ['servicio_id', 'profesional_id', 'fecha_inicio', 'hora', 'dias', 'cantidad'],
            static fn (array $a): array => $agenda()->proponerSerie(
                $texto($a, 'servicio_id'), $texto($a, 'profesional_id'), $texto($a, 'fecha_inicio'), $texto($a, 'hora'),
                is_array($a['dias'] ?? null) ? $a['dias'] : [], (int) ($a['cantidad'] ?? 0)
            )
        );

        Herramientas::registrar(
            'reservar_serie',
            'Reserva juntas las sesiones de un plan ya aprobado por el paciente. O se reservan todas o ninguna.',
            [
                'servicio_id' => $servicio,
                'profesional_id' => $profesional,
                'sesiones' => [
                    'type' => 'array',
                    'description' => 'Sesiones a reservar, tomadas del plan propuesto.',
                    'items' => ['type' => 'object', 'properties' => ['fecha' => $fecha, 'hora' => $hora], 'required' => ['fecha', 'hora']],
                ],
            ] + $paciente,
            ['servicio_id', 'profesional_id', 'sesiones', 'paciente_nombre', 'paciente_telefono', 'cobertura'],
            static fn (array $a, array $ctx): array => $agenda()->reservarSerie(
                (int) $ctx['conversacion_id'], $texto($a, 'servicio_id'), $texto($a, 'profesional_id'),
                array_values(array_filter(is_array($a['sesiones'] ?? null) ? $a['sesiones'] : [], 'is_array')),
                $texto($a, 'paciente_nombre'), $texto($a, 'paciente_telefono'), $texto($a, 'cobertura')
            )
        );
    }
}
