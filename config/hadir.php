<?php

return [
    'holiday_sources' => [
        'API Hari Libur' => 'https://api-harilibur.netlify.app/api?year={year}',
        'Data Hari Libur (GitHub)' => 'https://raw.githubusercontent.com/andifahruddinakas/api-hari-libur/main/data/{year}.json',
    ],
    'timezone' => 'Asia/Jakarta',
    'google_maps_browser_key' => env('GOOGLE_MAPS_BROWSER_KEY', ''),
    'google_maps_map_id' => env('GOOGLE_MAPS_MAP_ID', 'DEMO_MAP_ID'),
    'gps_max_age' => 30,
    'same_checkout_location' => env('ATTENDANCE_SAME_LOCATION', false),
    'face_url' => env('FACE_PROVIDER_URL'),
    'face_token' => env('FACE_PROVIDER_TOKEN'),
    'face_photo_python' => env('FACE_PHOTO_PYTHON'),
    'face_photo_models' => env('FACE_PHOTO_MODELS'),
    'simpeg_driver' => env('SIMPEG_DRIVER', 'http'),
    'simpeg_db' => [
        'host' => env('SIMPEG_DB_HOST', '127.0.0.1'),
        'port' => (int) env('SIMPEG_DB_PORT', 3306),
        'database' => env('SIMPEG_DB_DATABASE', ''),
        'username' => env('SIMPEG_DB_USERNAME', ''),
        'password' => env('SIMPEG_DB_PASSWORD', ''),
        'nip_column' => env('SIMPEG_NIP_COLUMN', 'id_peg'),
    ],
    'simpeg_url' => env('SIMPEG_URL'),
    'simpeg_token' => env('SIMPEG_TOKEN'),
    'simpeg_api' => [
        'url' => env('SIMPEG_API_URL'),
        'app' => env('SIMPEG_API_APP'),
        'token' => env('SIMPEG_API_TOKEN'),
    ],
    'token_days' => 60,
];
