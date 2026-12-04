<?php
declare(strict_types=1);

/**
 * Cliente mínimo de la API de Gemini (generateContent por REST, sin SDK).
 *
 * Importante: el contenido que devuelve el modelo se maneja como objeto
 * (stdClass) y se reenvía tal cual. Así se conservan las firmas de
 * pensamiento (thoughtSignature) que Gemini 3 y 4 exigen de vuelta en las
 * llamadas a funciones, y un "args": {} no se convierte en [].
 */
final class Gemini
{
    /** Aviso no fatal del último pedido (por ejemplo, se quitó thinkingConfig). */
    public ?string $aviso = null;

    /** Tiempos del último pedido HTTP, en milisegundos: conexion (DNS + TCP + TLS), espera y total. */
    public array $tiempos = [];

    /** Reintentos hechos en la última llamada a generar(). */
    public int $reintentos = 0;

    /** Conexión reutilizada entre los pedidos de una misma respuesta del bot. */
    private ?CurlHandle $ch = null;

    public function __construct(
        private readonly string $clave,
        private readonly string $modelo,
        private readonly string $url,
        private string $pensamiento = '',
        private readonly bool $soloIpv4 = false,
    ) {
    }

    public static function desdeConfig(): self
    {
        return new self(
            (string) Config::get('gemini_api_key'),
            (string) Config::get('gemini_modelo'),
            rtrim((string) Config::get('gemini_url'), '/'),
            (string) Config::get('gemini_pensamiento'),
            (bool) Config::get('gemini_ipv4'),
        );
    }

    public function modelo(): string
    {
        return $this->modelo;
    }

    /**
     * @param array $contenidos    historial en formato Gemini (arrays u objetos)
     * @param array $herramientas  functionDeclarations
     * @return array{content: stdClass, finishReason: string, uso: array, ms: int}
     */
    public function generar(string $sistema, array $contenidos, array $herramientas = [], float $temperatura = 0.3, int $maxTokens = 2048): array
    {
        if ($this->clave === '') {
            throw new GeminiError('config', 'Falta la clave de Gemini (gemini_api_key).');
        }
        $cuerpo = [
            'contents' => $contenidos,
            'generationConfig' => ['temperature' => $temperatura, 'maxOutputTokens' => $maxTokens],
        ];
        if ($sistema !== '') {
            $cuerpo['systemInstruction'] = ['parts' => [['text' => $sistema]]];
        }
        if ($herramientas !== []) {
            $cuerpo['tools'] = [['functionDeclarations' => $herramientas]];
        }
        if ($this->pensamiento !== '') {
            $cuerpo['generationConfig']['thinkingConfig'] = ['thinkingLevel' => $this->pensamiento];
        }

        $inicio = microtime(true);
        $this->reintentos = 0;
        $ruta = '/models/' . rawurlencode($this->modelo) . ':generateContent';
        [$http, $json, $crudo] = $this->pedir('POST', $ruta, $cuerpo);

        // Si el modelo no acepta el nivel de pensamiento, se reintenta sin él.
        if ($http === 400 && isset($cuerpo['generationConfig']['thinkingConfig'])
            && stripos($crudo, 'thinking') !== false) {
            unset($cuerpo['generationConfig']['thinkingConfig']);
            $this->aviso = 'El modelo rechazó thinkingConfig; se siguió sin él. Poné gemini_pensamiento en \'\'.';
            $this->pensamiento = '';
            $this->reintentos++;
            [$http, $json, $crudo] = $this->pedir('POST', $ruta, $cuerpo);
        }
        // Errores pasajeros del servidor: un solo reintento.
        if ($http === 500 || $http === 503) {
            usleep(1_200_000);
            $this->reintentos++;
            [$http, $json, $crudo] = $this->pedir('POST', $ruta, $cuerpo);
        }
        if ($http !== 200) {
            $mensaje = $json->error->message ?? ('HTTP ' . $http);
            throw new GeminiError($http === 429 ? 'cuota' : 'api', (string) $mensaje, $http);
        }

        $candidato = $json->candidates[0] ?? null;
        $motivo = (string) ($candidato->finishReason ?? '');
        if ($candidato === null) {
            $bloqueo = (string) ($json->promptFeedback->blockReason ?? 'sin candidatos');
            throw new GeminiError('vacio', 'Respuesta sin candidatos: ' . $bloqueo);
        }
        $content = $candidato->content ?? null;
        if (!$content instanceof stdClass || empty($content->parts)) {
            throw new GeminiError('vacio', 'Respuesta sin contenido (finishReason=' . $motivo . ').');
        }
        $content->role = 'model';

        return [
            'content' => $content,
            'finishReason' => $motivo,
            'uso' => (array) ($json->usageMetadata ?? []),
            'ms' => (int) round((microtime(true) - $inicio) * 1000),
        ];
    }

    /** Nombres de los modelos que la clave puede usar con generateContent. */
    public function listarModelos(): array
    {
        if ($this->clave === '') {
            throw new GeminiError('config', 'Falta la clave de Gemini (gemini_api_key).');
        }
        [$http, $json] = $this->pedir('GET', '/models?pageSize=200', null);
        if ($http !== 200) {
            throw new GeminiError($http === 429 ? 'cuota' : 'api', (string) ($json->error->message ?? 'HTTP ' . $http), $http);
        }
        $nombres = [];
        foreach ($json->models ?? [] as $m) {
            if (in_array('generateContent', (array) ($m->supportedGenerationMethods ?? []), true)) {
                $nombres[] = preg_replace('#^models/#', '', (string) $m->name);
            }
        }
        return $nombres;
    }

    /** Llamadas a funciones pedidas por el modelo, en orden. */
    public static function llamadas(stdClass $content): array
    {
        $lista = [];
        foreach ($content->parts ?? [] as $parte) {
            if (isset($parte->functionCall)) {
                $lista[] = [
                    'nombre' => (string) ($parte->functionCall->name ?? ''),
                    'args' => json_decode(json_encode($parte->functionCall->args ?? new stdClass()), true) ?: [],
                ];
            }
        }
        return $lista;
    }

    /** Texto visible de la respuesta (sin resúmenes de pensamiento). */
    public static function texto(stdClass $content): string
    {
        $texto = '';
        foreach ($content->parts ?? [] as $parte) {
            if (isset($parte->text) && empty($parte->thought)) {
                $texto .= $parte->text;
            }
        }
        return trim($texto);
    }

    /** @return array{0:int,1:stdClass,2:string} código HTTP, JSON decodificado y cuerpo crudo */
    private function pedir(string $metodo, string $ruta, ?array $cuerpo): array
    {
        if ($this->ch === null) {
            $this->ch = curl_init();
        } else {
            curl_reset($this->ch);   // limpia las opciones pero conserva la conexión abierta
        }
        $opciones = [
            CURLOPT_URL => $this->url . $ruta,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $this->clave],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
        ];
        if ($cuerpo !== null) {
            $opciones[CURLOPT_POSTFIELDS] = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($this->soloIpv4) {
            $opciones[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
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
            throw new GeminiError('red', 'No se pudo conectar con Gemini: ' . curl_error($this->ch));
        }
        $json = json_decode((string) $crudo);
        return [$http, $json instanceof stdClass ? $json : new stdClass(), (string) $crudo];
    }
}
