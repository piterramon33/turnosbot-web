<?php
declare(strict_types=1);

/**
 * Bucle de conversación: guarda el mensaje, llama al modelo (Gemini o Claude), ejecuta las
 * herramientas que pida y repite hasta tener una respuesta en texto.
 */
final class Bot
{
    private const MAX_PASOS = 6;
    private const MAX_HISTORIAL = 40;

    public const MSG_CUOTA = 'Uy, en este momento tengo muchas consultas juntas. ¿Me escribís de nuevo en un minuto?';
    public const MSG_ERROR = 'Perdón, tuve un problema para procesar tu mensaje. Probá de nuevo en un ratito.';
    public const MSG_SIN_SALIDA = 'No pude resolverlo por acá. Te conviene hablarlo con recepción.';

    public function __construct(private readonly Gemini|Claude $gemini, private readonly PDO $db)
    {
    }

    public function crearConversacion(string $canal = 'web'): array
    {
        $token = bin2hex(random_bytes(16));
        $ahora = Db::ahora();
        $this->db->prepare('INSERT INTO conversaciones (token, canal, estado, creado, actualizado) VALUES (?, ?, ?, ?, ?)')
            ->execute([$token, $canal, 'bot', $ahora, $ahora]);
        $id = (int) $this->db->lastInsertId();
        $this->guardar($id, 'saludo', null, (string) Prompt::centro()['saludo']);
        return ['id' => $id, 'token' => $token, 'estado' => 'bot'];
    }

    public function conversacion(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $s = $this->db->prepare('SELECT id, token, estado FROM conversaciones WHERE token = ?');
        $s->execute([$token]);
        $fila = $s->fetch();
        if (!$fila) {
            return null;
        }
        // Sin derivación, el bot retoma los chats que hubieran quedado en manos de recepción.
        $estado = Prompt::derivaARecepcion() ? $fila['estado'] : 'bot';
        return ['id' => (int) $fila['id'], 'token' => $fila['token'], 'estado' => $estado];
    }

    /** Guarda un mensaje sin pasar por el modelo (conversación en manos de recepción). */
    public function anotar(int $convId, string $texto): void
    {
        $this->guardar($convId, 'user', ['role' => 'user', 'parts' => [['text' => $texto]]], $texto);
    }

    public function responder(int $convId, string $texto): string
    {
        $idUsuario = $this->guardar($convId, 'user', ['role' => 'user', 'parts' => [['text' => $texto]]], $texto);
        $ctx = ['conversacion_id' => $convId];
        $historialCortado = false;
        $paso = 0;

        while ($paso < self::MAX_PASOS) {
            try {
                $r = $this->gemini->generar(Prompt::sistema(), $this->historial($convId), Herramientas::declaraciones());
            } catch (GeminiError $e) {
                // Si la API rechaza el historial, se corta y se reintenta una vez con el mensaje actual.
                if ($e->http === 400 && $paso === 0 && !$historialCortado) {
                    $historialCortado = true;
                    $this->guardar($convId, 'corte', null, (string) $idUsuario);
                    Db::registrar($convId, 'historial_cortado', ['mensaje' => $e->getMessage()]);
                    continue;
                }
                Db::registrar($convId, 'error_gemini', ['tipo' => $e->tipo, 'http' => $e->http, 'mensaje' => $e->getMessage()]);
                return $this->respaldo($convId, $texto, $e->tipo === 'cuota' ? self::MSG_CUOTA : self::MSG_ERROR);
            }
            $paso++;
            Db::registrar($convId, 'gemini', ['paso' => $paso, 'ms' => $r['ms'], 'uso' => $r['uso']]);

            $content = $r['content'];
            $llamadas = Gemini::llamadas($content);
            if ($llamadas === []) {
                $respuesta = Gemini::texto($content);
                if ($respuesta === '') {
                    return $this->respaldo($convId, $texto, self::MSG_ERROR);
                }
                $this->guardar($convId, 'model', $content, $respuesta);
                return $respuesta;
            }

            // El contenido del modelo se guarda tal cual (firmas incluidas) y las
            // respuestas de todas las funciones van juntas en un solo turno.
            $this->guardar($convId, 'model', $content, null);
            $partes = [];
            foreach ($llamadas as $llamada) {
                $resultado = Herramientas::ejecutar($llamada['nombre'], $llamada['args'], $ctx);
                $partes[] = ['functionResponse' => ['name' => $llamada['nombre'], 'response' => (object) $resultado]];
            }
            $this->guardar($convId, 'tool', ['role' => 'user', 'parts' => $partes], null);
        }

        Db::registrar($convId, 'tope_de_pasos', ['pasos' => self::MAX_PASOS]);
        $telefono = Prompt::derivaARecepcion() ? '' : ' Podés llamar al ' . Prompt::centro()['telefono_recepcion'] . '.';
        return $this->cerrarCon($convId, self::MSG_SIN_SALIDA . $telefono);
    }

    /** Mensajes que ve la persona en el chat, a partir de un id. */
    public function mensajesVisibles(int $convId, int $desdeId = 0): array
    {
        $s = $this->db->prepare("SELECT id, rol, texto, creado FROM mensajes
            WHERE conversacion_id = ? AND id > ? AND texto IS NOT NULL AND rol IN ('saludo', 'user', 'model', 'recepcion')
            ORDER BY id");
        $s->execute([$convId, $desdeId]);
        return array_map(static fn (array $f): array => [
            'id' => (int) $f['id'],
            'de' => $f['rol'] === 'user' ? 'paciente' : ($f['rol'] === 'recepcion' ? 'recepcion' : 'bot'),
            'texto' => $f['texto'],
            'hora' => substr($f['creado'], 11, 5),
        ], $s->fetchAll());
    }

    /** Historial en formato Gemini: empieza en un mensaje del usuario y respeta el último corte. */
    public function historial(int $convId): array
    {
        $s = $this->db->prepare("SELECT texto FROM mensajes WHERE conversacion_id = ? AND rol = 'corte' ORDER BY id DESC LIMIT 1");
        $s->execute([$convId]);
        $desde = (int) ($s->fetchColumn() ?: 0);

        $s = $this->db->prepare("SELECT rol, contenido FROM mensajes
            WHERE conversacion_id = ? AND id >= ? AND rol IN ('user', 'model', 'tool')
            ORDER BY id DESC LIMIT " . self::MAX_HISTORIAL);
        $s->execute([$convId, $desde]);
        $filas = array_reverse($s->fetchAll());
        while ($filas !== [] && $filas[0]['rol'] !== 'user') {
            array_shift($filas);
        }

        $contenidos = [];
        $rolAnterior = null;
        foreach ($filas as $fila) {
            $contenido = json_decode((string) $fila['contenido']);
            if (!$contenido instanceof stdClass) {
                continue;
            }
            if ($fila['rol'] === 'user' && $rolAnterior === 'user') {
                // Dos mensajes seguidos del usuario se envían como un solo turno.
                $ultimo = $contenidos[count($contenidos) - 1];
                $ultimo->parts = array_merge($ultimo->parts, $contenido->parts);
            } else {
                $contenidos[] = $contenido;
            }
            $rolAnterior = $fila['rol'];
        }
        return $contenidos;
    }

    private function cerrarCon(int $convId, string $texto): string
    {
        $this->guardar($convId, 'model', ['role' => 'model', 'parts' => [['text' => $texto]]], $texto);
        return $texto;
    }

    /**
     * Si la IA no responde (sin clave, sin saldo, caída), la demo sigue atendiendo
     * en modo de respaldo con los datos de ejemplo del centro (app/Respaldo.php).
     */
    private function respaldo(int $convId, string $texto, string $mensajeError): string
    {
        try {
            $respuesta = Respaldo::responder($convId, $texto);
            Db::registrar($convId, 'respaldo', ['ok' => true]);
        } catch (Throwable $e) {
            Db::registrar($convId, 'error_respaldo', ['mensaje' => $e->getMessage()]);
            $respuesta = $mensajeError;
        }
        return $this->cerrarCon($convId, $respuesta);
    }

    private function guardar(int $convId, string $rol, array|stdClass|null $contenido, ?string $texto): int
    {
        $json = $contenido === null ? null : json_encode($contenido, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ahora = Db::ahora();
        $this->db->prepare('INSERT INTO mensajes (conversacion_id, rol, contenido, texto, creado) VALUES (?, ?, ?, ?, ?)')
            ->execute([$convId, $rol, $json, $texto, $ahora]);
        $id = (int) $this->db->lastInsertId();
        $this->db->prepare('UPDATE conversaciones SET actualizado = ? WHERE id = ?')->execute([$ahora, $convId]);
        return $id;
    }
}
