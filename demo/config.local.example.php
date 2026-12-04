<?php
// Copiá este archivo como config.local.php y completá los valores.
// config.local.php no se sube a ningún repositorio ni se comparte.
return [
    // Qué modelo atiende el chat: 'anthropic' (Claude) o 'gemini'.
    'proveedor' => 'anthropic',

    // Clave de la Claude Console (platform.claude.com → API keys). Empieza con sk-ant-
    'anthropic_api_key' => '',

    // Modelo de Claude. Haiku es el más rápido y barato; Sonnet razona mejor.
    'anthropic_modelo' => 'claude-haiku-5-5',

    // --- Solo si 'proveedor' => 'gemini' ---
    // Clave de Google AI Studio (aistudio.google.com → Get API key).
    'gemini_api_key' => '',

    // Modelo. Si el diagnóstico dice que no existe, elegí uno de la lista que muestra.
    'gemini_modelo' => 'gemini-3.6-flash',

    // Cuánto "piensa" el modelo antes de responder: minimal (más rápido), low, medium o high.
    // Elegilo con la medición de velocidad de diagnostico.php.
    'gemini_pensamiento' => 'low',

    // Texto largo al azar. Con él se abre diagnostico.php?t=ESE_TEXTO
    'diag_token' => '',

    // Clave del panel de recepción (se usa a partir de la parte 4).
    'panel_clave' => '',

    // Para usar MySQL en lugar del archivo SQLite:
    // 'db_dsn' => 'mysql:host=127.0.0.1;dbname=NOMBRE;charset=utf8mb4',
    // 'db_usuario' => '',
    // 'db_clave' => '',
];
