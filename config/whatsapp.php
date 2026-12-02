<?php

return [
    'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    'cron_token' => env('CRON_TOKEN'),

    // Fallback values. Every one of these can be overridden in Admin > Settings
    // (global) and some per client / per campaign, so no code change is needed.
    'defaults' => [
        'default_country_code' => '91',
        'api_version' => 'v21.0',
        'batch_size' => 100,
        'batch_pause_minutes' => 0,
        'send_delay_ms' => 150,
        'max_run_seconds' => 45,
        'max_attempts' => 3,
        'retry_backoff_minutes' => 5,
        'retryable_codes' => '130429,131000,131016,131056,80007,4,17,613,368',
        'stale_processing_minutes' => 10,
        'import_chunk_rows' => 2000,
        'http_timeout' => 20,
        'optout_keywords' => 'STOP,UNSUBSCRIBE,CANCEL,END',
        'optin_keywords' => 'START,SUBSCRIBE',
        'optout_reply' => '',
        'optin_reply' => '',
    ],
];
