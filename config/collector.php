<?php

return [
    'enabled' => (bool) env('COLLECTOR_ENABLED', false),
    'base_url' => env('COLLECTOR_BASE_URL', 'https://www.e-leiloes.pt/api'),
    'normal_rps' => (float) env('COLLECTOR_NORMAL_RPS', 1),
    'closing_rps' => (float) env('COLLECTOR_CLOSING_RPS', 5),
    'media_rps' => (float) env('COLLECTOR_MEDIA_RPS', 1),
    'media_backlog_limit' => (int) env('COLLECTOR_MEDIA_BACKLOG_LIMIT', 1000),
    'media_backlog_hours' => (int) env('COLLECTOR_MEDIA_BACKLOG_HOURS', 24),
    'process_hmac_key' => env('PROCESS_HMAC_KEY'),
    'replay_db_url' => env('COLLECTOR_REPLAY_DB_URL'),
    'timeout' => 20,
    'page_size' => 12,
    'attempts' => 5,
    'refresh_after' => 86400,
    'final_checks' => [0, 3600, 86400, 604800],
    'max_media_bytes' => 12 * 1024 * 1024,
];
