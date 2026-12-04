<?php
declare(strict_types=1);

/**
 * Cliente mínimo de la API de Claude (Messages por REST, sin SDK).
 *
 * Tiene la misma forma que la clase Gemini: recibe el historial en formato
 * Gemini (role user/model, parts con text, functionCall y functionResponse),
 * lo traduce al formato de Claude y devuelve la respuesta otra vez en formato
 * Gemini. Así el bot, la base de datos y las pruebas no cambian.
 *
 * Los id de cada tool_use se guardan dentro de functionCall->id. Las
 * respuestas de funciones se emparejan por orden con las llamadas del turno
 * anterior, que es como las arma Bot.
 */
final class Claude
{
    private const VERSION_API = '2023-06-01';

    public ?string $aviso = null;
    public array $tiempos = [];
    public int $reintentos = 0;
    private ?CurlHandle $ch = null;

    public function __construct(
        private readonly string $clave,
        private readonly string $modelo,
        private readonly string $url = 'https://api.anthropic.com',
    ) {
    }

    public static function desdeConfig(): self
    {
        return new self(
            (string) Config::get('anthropic_api_key'),
            (string) Config::get('anthropic_modelo'),
            rtrim((string) Config::get('anthropic_url'), '/'),
        );
    }

    public function modelo(): string
    {
        return $this->modelo;
    }

    /**
     * @param array $contenidos    historial en formato Gemini (arrays u objetos)
     * @param array $herramientas  functionDeclarations en formato Gemini
     * @return array{content: stdClass, finishReason: string, uso: array, ms: int}
     */
    public function generar(string $sistema, array $contenidos, array $herramientas = [], float $temperatura = 0.3, int $maxTokens = 2048): array
    {
        // Los modelos Claude 5.5 no aceptan `temperature`: se recibe por compatibilidad con Gemini y no se envía.
        unset($temperatura);
        if ($this->clave === '') {
            throw new GeminiError('config', 'Falta la clave de Claude (anthropic_api_key).');
        }
        $cuerpo = [
            'model' => $this->modelo,
            'max_tokens' => $maxTokens,
            'messages' => self::mensajes($contenidos),
        ];
        if ($sistema !== '') {
            // Las herramientas y el sistema casi no cambian entre mensajes: se marcan para la caché.
            $cuerpo['system'] = [['type' => 'text', 'text' => $sistema, 'cache_control' => ['type' => 'ephemeral']]];
        }
        if ($herramientas !== []) {
            $cuerpo['tools'] = self::herramientas($herramientas);
        }

        $inicio = microtime(true);
        $this->reintentos = 0;
        [$http, $json] = $this->pedir('POST', '/v1/messages', $cuerpo);
        // Errores pasajeros (servidor o sobrecarga): un solo reintento.
        if (in_array($http, [500, 502, 503, 529], true)) {
            usleep(1_200_000);
            $this->reintentos++;
            [$http, $json] = $this->pedir('POST', '/v1/messages', $cuerpo);
        }
        if ($http !== 200) {
            $mensaje = (string) ($json->error->message ?? ('HTTP ' . $http));
            $tipo = match (true) {
                $http === 429, $http === 529 => 'cuota',
                default => 'api',
            };
            throw new GeminiError($tipo, $mensaje, $http);
        }

        $partes = [];
        foreach ($json->content ?? [] as $bloque) {
            if (($bloque->type ?? '') === 'text' && ($bloque->text ?? '') !== '') {
                $partes[] = (object) ['text' => (string) $bloque->text];
            } elseif (($bloque->type ?? '') === 'tool_use') {
                $args = $bloque->input ?? new stdClass();
                $partes[] = (object) ['functionCall' => (object) [
                    'id' => (string) $bloque->id,
                    'name' => (string) $bloque->name,
                    'args' => $args instanceof stdClass ? $args : new stdClass(),
                ]];
            }
        }
        if ($partes === []) {
            throw new GeminiError('vacio', 'Respuesta sin contenido (stop_reason=' . ($json->stop_reason ?? '') . ').');
        }
        $u = $json->usage ?? new stdClass();
        $entrada = (int) ($u->input_tokens ?? 0) + (int) ($u->cache_read_input_tokens ?? 0) + (int) ($u->cache_creation_input_tokens ?? 0);
        $salida = (int) ($u->output_tokens ?? 0);

        return [
            'content' => (object) ['role' => 'model', 'parts' => $partes],
            'finishReason' => (string) ($json->stop_reason ?? ''),
            'uso' => [
                'promptTokenCount' => $entrada,
                'candidatesTokenCount' => $salida,
                'totalTokenCount' => $entrada + $salida,
                'cacheLeidos' => (int) ($u->cache_read_input_tokens ?? 0),
            ],
            'ms' => (int) round((microtime(true) - $inicio) * 1000),
        ];
    }

    /** Ids de los modelos que la clave puede usar. */
    public function listarModelos(): array
    {
        if ($this->clave === '') {
            throw new GeminiError('config', 'Falta la clave de Claude (anthropic_api_key).');
        }
        [$http, $json] = $this->pedir('GET', '/v1/models?limit=100', null);
        if ($http !== 200) {
            throw new GeminiError($http === 429 ? 'cuota' : 'api', (string) ($json->error->message ?? 'HTTP ' . $http), $http);
        }
        return array_values(array_map(static fn ($m): string => (string) $m->id, $json->data ?? []));
    }

    /** Traduce el historial de formato Gemini a mensajes de Claude. */
    public static function mensajes(array $contenidos): array
    {
        $mensajes = [];
        $idsPendientes = [];   // ids de las llamadas del último turno del modelo
        $n = 0;
        foreach ($contenidos as $c) {
            $c = json_decode(json_encode($c));   // todo a objetos, sin perder {}
            $rol = ($c->role ?? 'user') === 'model' ? 'assistant' : 'user';
            $bloques = [];
            $ids = [];
            foreach ($c->parts ?? [] as $p) {
                if (!empty($p->thought)) {
                    continue;
                }
                if (isset($p->functionCall)) {
                    $id = (string) ($p->functionCall->id ?? '');
                    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
                        $id = 'toolu_hist' . (++$n);   // llamadas guardadas en la época de Gemini
                    }
                    $ids[] = $id;
                    $args = $p->functionCall->args ?? new stdClass();
                    $bloques[] = ['type' => 'tool_use', 'id' => $id, 'name' => (string) $p->functionCall->name,
                        'input' => $args instanceof stdClass ? $args : new stdClass()];
                } elseif (isset($p->functionResponse)) {
                    $id = array_shift($idsPendientes);
                    if ($id === null) {
                        continue;   // respuesta sin llamada: Claude la rechazaría
                    }
                    $bloques[] = ['type' => 'tool_result', 'tool_use_id' => $id,
                        'content' => json_encode($p->functionResponse->response ?? new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                } elseif (isset($p->text) && trim((string) $p->text) !== '') {
                    $bloques[] = ['type' => 'text', 'text' => (string) $p->text];
                }
            }
            // Llamadas que quedaron sin respuesta (por un corte o un error): se responden
            // con un error para que Claude no rechace el historial.
            if ($idsPendientes !== [] && ($rol === 'user' || $bloques !== [])) {
                $faltantes = array_map(static fn (string $id): array =>
                    ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => '{"error":"sin respuesta"}'], $idsPendientes);
                $idsPendientes = [];
                if ($rol === 'user') {
                    $bloques = array_merge($bloques, $faltantes);
                } else {
                    $mensajes[] = ['role' => 'user', 'content' => $faltantes];
                }
            }
            if ($rol === 'assistant' && $bloques !== []) {
                $idsPendientes = $ids;
            }
            if ($bloques === []) {
                continue;
            }

            $ultimo = count($mensajes) - 1;
            if ($ultimo >= 0 && $mensajes[$ultimo]['role'] === $rol) {
                $mensajes[$ultimo]['content'] = array_merge($mensajes[$ultimo]['content'], $bloques);
            } else {
                $mensajes[] = ['role' => $rol, 'content' => $bloques];
            }
        }
        // Claude exige que la conversación empiece con el usuario.
        while ($mensajes !== [] && $mensajes[0]['role'] !== 'user') {
            array_shift($mensajes);
        }
        // Los resultados de herramientas tienen que ir primero dentro del turno del usuario.
        foreach ($mensajes as &$m) {
            if ($m['role'] === 'user') {
                usort($m['content'], static fn (array $a, array $b): int =>
                    ($a['type'] === 'tool_result' ? 0 : 1) <=> ($b['type'] === 'tool_result' ? 0 : 1));
            }
        }
        unset($m);
        return $mensajes;
    }

    /** functionDeclarations de Gemini → tools de Claude. */
    public static function herramientas(array $declaraciones): array
    {
        $tools = array_map(static fn (array $d): array => [
            'name' => $d['name'],
            'description' => $d['description'] ?? '',
            'input_schema' => $d['parameters'] ?? ['type' => 'object', 'properties' => new stdClass()],
        ], $declaraciones);
        return $tools;
    }

    /** @return array{0:int,1:stdClass} */
    private function pedir(string $metodo, string $ruta, ?array $cuerpo): array
    {
        if ($this->ch === null) {
            $this->ch = curl_init();
        } else {
            curl_reset($this->ch);
        }
        $opciones = [
            CURLOPT_URL => $this->url . $ruta,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-api-key: ' . $this->clave,
                'anthropic-version: ' . self::VERSION_API,
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
        ];
        if ($cuerpo !== null) {
            $opciones[CURLOPT_POSTFIELDS] = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($this->ch, $opciones);
        $crudo = curl_exec($this->ch);
        $http = (int) curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE);
        $conexion = (float) curl_getinfo($this->ch, CURLINFO_APPCONNECT_TIME) ?: (float) curl_getinfo($this->ch, CURLINFO_CONNECT_TIME);
        $primerByte = (float) curl_getinfo($this->ch, CURLINFO_STARTTRANSFER_TIME);
        $this->tiempos = [
            'conexion' => (int) round($conexion * 1000),
            'espera' => (int) round(max(0, $primerByte - $conexion) * 1000),
            'total' => (int) round((float) curl_getinfo($this->ch, CURLINFO_TOTAL_TIME) * 1000),
        ];
        if ($crudo === false) {
            throw new GeminiError('red', 'No se pudo conectar con Claude: ' . curl_error($this->ch));
        }
        $json = json_decode((string) $crudo);
        return [$http, $json instanceof stdClass ? $json : new stdClass()];
    }
}
