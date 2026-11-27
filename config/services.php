<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Alertas por Telegram (AlertService). Se leen aquí y no con env() en el servicio: con la caché de
    // configuración de producción, env() fuera de config/ devuelve null.
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN', ''),
        'chat_id' => env('TELEGRAM_CHAT_ID', ''),
    ],

    'ollama' => [
        'url' => env('OLLAMA_URL', 'http://localhost:11434'),
        // Modelo local que responde si el modelo principal (en la nube) falla o devuelve vacío.
        'respaldo' => env('OLLAMA_MODELO_RESPALDO', 'qwen3.5:9b'),
        // Tamaño máximo (GB) de un modelo local que Ollama logra cargar en el servidor; los más pesados se muestran deshabilitados.
        'max_gb' => (float) env('OLLAMA_MAX_GB', 13),
    ],

];
