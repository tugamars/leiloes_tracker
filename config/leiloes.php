<?php

return [
    'api_key' => env('LEILOES_API_KEY'),
    'storage_disk' => env('LEILOES_STORAGE_DISK', env('FILESYSTEM_DISK', 'local')),
    'tile_url' => env('LEILOES_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
];
