<?php

return [
    'max_package_bytes' => (int) env('UPDATE_MAX_PACKAGE_BYTES', 314572800),
    'max_uncompressed_bytes' => (int) env('UPDATE_MAX_UNCOMPRESSED_BYTES', 700000000),
    'max_files' => (int) env('UPDATE_MAX_FILES', 30000),
    'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('UPDATE_ALLOWED_HOSTS', ''))))),
];
