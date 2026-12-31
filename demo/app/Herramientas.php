<?php
declare(strict_types=1);

/**
 * Registro de herramientas que el modelo puede pedir. Cada una valida su
 * entrada, devuelve siempre un array y deja constancia en la tabla registro.
 */
final class Herramientas
{
    /** @var array<string, array{decl: array, fn: callable}> */
    private static array $registro = [];

    public static function registrar(string $nombre, string $descripcion, array $propiedades, array $requeridos, callable $fn): void
    {
        $decl = ['name' => $nombre, 'description' => $descripcion];
        if ($propiedades !== []) {
            $decl['parameters'] = ['type' => 'object', 'properties' => $propiedades];
            if ($requeridos !== []) {
                $decl['parameters']['required'] = $requeridos;
            }
        }
        self::$registro[$nombre] = ['decl' => $decl, 'fn' => $fn];
    }

    public static function declaraciones(): array
    {
        return array_values(array_column(self::$registro, 'decl'));
    }

    /** @param array $ctx contexto de la conversación: ['conversacion_id' => int] */
    public static function ejecutar(string $nombre, array $args, array $ctx): array
    {
        $inicio = microtime(true);
        if (!isset(self::$registro[$nombre])) {
            $resultado = ['error' => "La herramienta '$nombre' no existe."];
        } else {
            try {
                $resultado = (self::$registro[$nombre]['fn'])($args, $ctx);
            } catch (Throwable $e) {
                $resultado = ['error' => 'La herramienta falló: ' . $e->getMessage()];
            }
        }
        Db::registrar($ctx['conversacion_id'] ?? null, 'herramienta', [
            'nombre' => $nombre,
            'args' => $args,
            'resultado' => $resultado,
            'ms' => (int) round((microtime(true) - $inicio) * 1000),
        ]);
        return $resultado;
    }

    /** Herramientas que no son de agenda (esas se suman en AgendaHerramientas). */
    public static function cargarBase(): void
    {
        if (!Prompt::derivaARecepcion()) {
            return;
        }
        self::registrar(
            'derivar_a_recepcion',
            'Pasa la conversación a una persona de recepción. Usala cuando el paciente pide hablar con alguien, '
            . 'cuando hay un reclamo o cuando no pudiste resolver su pedido.',
            ['motivo' => ['type' => 'string', 'description' => 'Resumen breve de lo que necesita el paciente.']],
            ['motivo'],
            static function (array $args, array $ctx): array {
                $motivo = trim((string) ($args['motivo'] ?? ''));
                if ($motivo === '') {
                    return ['error' => 'Falta el motivo de la derivación.'];
                }
                $motivo = mb_substr($motivo, 0, 300);
                Db::pdo()->prepare("UPDATE conversaciones SET estado = 'humano', actualizado = ? WHERE id = ?")
                    ->execute([Db::ahora(), $ctx['conversacion_id']]);
                Db::registrar($ctx['conversacion_id'], 'derivacion', ['motivo' => $motivo]);
                return [
                    'ok' => true,
                    'aviso' => 'Recepción fue avisada y va a responder por este mismo chat en horario de atención.',
                ];
            }
        );
    }
}
