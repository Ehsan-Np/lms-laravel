<?php

declare(strict_types=1);

use Dotenv\Dotenv;

$root = dirname(__DIR__);
$mode = $argv[1] ?? 'app';
$output = $argv[2] ?? '';
if (! in_array($mode, ['app', 'restore'], true) || $output === '') {
    fwrite(STDERR, "Usage: php write-mysql-client-file.php app|restore OUTPUT\n");
    exit(2);
}

if ($mode === 'app') {
    require $root.'/vendor/autoload.php';
    $dotenv = Dotenv::createImmutable($root);
    $env = $dotenv->safeLoad();
    $values = [
        'host' => $env['DB_HOST'] ?? '127.0.0.1',
        'port' => $env['DB_PORT'] ?? '3306',
        'user' => $env['DB_USERNAME'] ?? '',
        'password' => $env['DB_PASSWORD'] ?? '',
        'database' => $env['DB_DATABASE'] ?? '',
    ];
} else {
    $values = [
        'host' => getenv('RESTORE_DB_HOST') ?: '127.0.0.1',
        'port' => getenv('RESTORE_DB_PORT') ?: '3306',
        'user' => getenv('RESTORE_DB_USERNAME') ?: '',
        'password' => getenv('RESTORE_DB_PASSWORD') ?: '',
        'database' => getenv('RESTORE_DB_NAME') ?: '',
    ];
}
if ($values['user'] === '' || $values['database'] === '') {
    fwrite(STDERR, "MySQL username/database are required.\n");
    exit(2);
}
$escape = static fn (string $value): string => str_replace(
    ['\\', '"', "\n", "\r"],
    ['\\\\', '\\"', '\\n', '\\r'],
    $value,
);
$contents = "[client]\n";
foreach ($values as $key => $value) {
    $contents .= $key.'="'.$escape((string) $value)."\"\n";
}
if (file_put_contents($output, $contents, LOCK_EX) === false || ! chmod($output, 0600)) {
    fwrite(STDERR, "Could not create a private temporary MySQL client file.\n");
    exit(2);
}
