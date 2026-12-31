<?php

namespace App\Services;

/**
 * Resolves the best available MySQL/MariaDB port signal without assuming a fixed host layout.
 * Discovery order is explicit DB URL/port, runtime port variables, non-default Laravel config,
 * local server config (including XAMPP), the default config value, then the conventional default.
 */
class DatabasePortDiscovery
{
    /** @var list<string> */
    private const ENV_KEYS = [
        'DB_URL', 'DATABASE_URL', 'MYSQL_URL', 'MARIADB_URL', 'CLEARDB_DATABASE_URL', 'JAWSDB_URL',
        'DB_HOST', 'DB_PORT', 'MYSQL_SERVICE_PORT', 'MARIADB_SERVICE_PORT', 'MYSQL_TCP_PORT', 'MYSQL_PORT', 'MARIADB_PORT',
    ];

    /** @var list<string> */
    private const URL_KEYS = ['DB_URL', 'DATABASE_URL', 'MYSQL_URL', 'MARIADB_URL', 'CLEARDB_DATABASE_URL', 'JAWSDB_URL'];

    /** @var list<string> */
    private const PORT_KEYS = ['DB_PORT', 'MYSQL_SERVICE_PORT', 'MARIADB_SERVICE_PORT', 'MYSQL_TCP_PORT', 'MYSQL_PORT', 'MARIADB_PORT'];

    /**
     * @param  array<string, string|int|null>|null  $environment  Optional deterministic environment override for tests.
     * @param  list<string>|null  $configurationFiles  Optional server-config paths override for tests.
     * @return array{port:int,detected:bool,source:string,message:string}
     */
    public function discover(?array $environment = null, ?array $configurationFiles = null): array
    {
        $environment ??= $this->environmentValues();

        foreach (self::URL_KEYS as $key) {
            if (! isset($environment[$key])) {
                continue;
            }
            $urlPort = $this->portFromUrl((string) $environment[$key]);
            if ($urlPort !== null) {
                return $this->result($urlPort, true, 'نشانی '.$key.' تنظیم‌شده در محیط سرور');
            }
        }

        $databasePort = $this->validPort($environment['DB_PORT'] ?? null);
        if ($databasePort !== null && $databasePort !== 3306) {
            return $this->result($databasePort, true, 'متغیر DB_PORT در محیط سرور');
        }

        foreach (['MYSQL_SERVICE_PORT', 'MARIADB_SERVICE_PORT', 'MYSQL_TCP_PORT', 'MYSQL_PORT', 'MARIADB_PORT'] as $key) {
            $port = $this->validPort($environment[$key] ?? null);
            if ($port !== null) {
                return $this->result($port, true, 'متغیر '.$key.' در محیط سرور');
            }
        }

        $configuredPort = $this->validPort($this->activeLaravelPort());
        if ($configuredPort !== null && $configuredPort !== 3306) {
            return $this->result($configuredPort, true, 'پیکربندی فعال اتصال پایگاه‌دادهٔ برنامه');
        }

        // A copied .env often still says the conventional 3306 after local XAMPP was
        // moved to another port. For loopback databases, the server's my.ini is a
        // stronger source than that stale conventional default. Never apply a local
        // machine's my.ini to a remote DB host.
        if ($this->targetsLocalDatabase($environment)) {
            foreach ($configurationFiles ?? $this->configurationFiles() as $path) {
                $port = $this->portFromConfigurationFile($path);
                if ($port !== null) {
                    $name = basename($path);
                    $isXampp = stripos($path, 'xampp') !== false;

                    return $this->result($port, true, $isXampp ? 'فایل تنظیمات MySQL در XAMPP ('.$name.')' : 'فایل تنظیمات MySQL/MariaDB ('.$name.')');
                }
            }
        }

        if ($databasePort !== null) {
            return $this->result($databasePort, true, 'متغیر DB_PORT در محیط سرور');
        }

        return $this->result(3306, false, 'پیش‌فرض رایج MySQL؛ پورت سرویس از تنظیمات میزبان قابل‌خواندن نبود');
    }

    /** @return array<string, string|int|null> */
    private function environmentValues(): array
    {
        $values = [];
        foreach (self::ENV_KEYS as $key) {
            $value = function_exists('env') ? env($key) : null;
            if ($value === null || $value === false || $value === '') {
                $value = getenv($key);
            }
            if ($value === false || $value === '') {
                $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
            }
            if ($value !== null && $value !== false && $value !== '') {
                $values[$key] = is_scalar($value) ? (string) $value : null;
            }
        }

        return $values;
    }

    private function activeLaravelPort(): mixed
    {
        $configuration = $this->activeLaravelDatabaseConfiguration();
        if ($configuration === null) {
            return null;
        }

        return $configuration->get('database.connections.'.$configuration->get('database.default', 'mysql').'.port');
    }

    private function activeLaravelHost(): mixed
    {
        $configuration = $this->activeLaravelDatabaseConfiguration();
        if ($configuration === null) {
            return null;
        }

        return $configuration->get('database.connections.'.$configuration->get('database.default', 'mysql').'.host');
    }

    private function activeLaravelDatabaseConfiguration(): mixed
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return null;
        }

        $configuration = app('config');
        $driver = (string) $configuration->get('database.default', 'mysql');

        return in_array($driver, ['mysql', 'mariadb'], true) ? $configuration : null;
    }

    /** @param array<string, string|int|null> $environment */
    private function targetsLocalDatabase(array $environment): bool
    {
        $host = $environment['DB_HOST'] ?? $this->activeLaravelHost() ?? '127.0.0.1';
        $host = strtolower(trim((string) $host, " \t\n\r\0\x0B[]"));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /** @return list<string> */
    private function configurationFiles(): array
    {
        $paths = [];
        $mysqlHome = getenv('MYSQL_HOME') ?: ($_ENV['MYSQL_HOME'] ?? $_SERVER['MYSQL_HOME'] ?? null);
        if (is_string($mysqlHome) && $mysqlHome !== '') {
            $paths[] = $this->join($mysqlHome, 'my.ini');
            $paths[] = $this->join($mysqlHome, 'my.cnf');
        }

        $roots = [];
        foreach ([base_path(), $_SERVER['DOCUMENT_ROOT'] ?? null] as $root) {
            if (! is_string($root) || $root === '') {
                continue;
            }
            $current = $root;
            for ($i = 0; $i < 6 && $current !== '' && ! in_array($current, $roots, true); $i++) {
                $roots[] = $current;
                $parent = dirname($current);
                if ($parent === $current) {
                    break;
                }
                $current = $parent;
            }
        }

        foreach ($roots as $root) {
            foreach (['mysql/bin/my.ini', 'mysql/my.ini', 'mysql/my.cnf', 'mariadb/my.ini', 'mariadb/my.cnf'] as $relative) {
                $paths[] = $this->join($root, $relative);
            }
        }

        foreach ([
            '/etc/my.cnf',
            '/etc/mysql/my.cnf',
            '/etc/mysql/mariadb.conf.d/50-server.cnf',
            '/etc/mysql/mysql.conf.d/mysqld.cnf',
            '/etc/mysql/my.cnf.d/server.cnf',
        ] as $path) {
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    private function join(string $base, string $relative): string
    {
        return rtrim($base, '/\\').DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
    }

    private function portFromUrl(string $url): ?int
    {
        $parts = parse_url($url);

        return is_array($parts) ? $this->validPort($parts['port'] ?? null) : null;
    }

    private function portFromConfigurationFile(string $path): ?int
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! is_array($contents)) {
            return null;
        }

        $sections = [];
        $section = '';
        foreach ($contents as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (preg_match('/\A\[([^\]]+)\]\z/', $line, $matches)) {
                $section = strtolower(trim($matches[1]));

                continue;
            }
            if (preg_match('/\Aport\s*=\s*([0-9]{1,5})\s*(?:[#;].*)?\z/i', $line, $matches)) {
                $port = $this->validPort($matches[1]);
                if ($port !== null) {
                    $sections[$section] = $port;
                }
            }
        }

        foreach (['mysqld', 'mariadb', 'server'] as $serverSection) {
            if (isset($sections[$serverSection])) {
                return $sections[$serverSection];
            }
        }
        foreach ($sections as $name => $port) {
            if (str_starts_with($name, 'mysqld-')) {
                return $port;
            }
        }

        // A client-only port does not prove which port the server is listening on.
        return null;
    }

    private function validPort(mixed $value): ?int
    {
        if (! is_scalar($value) || ! preg_match('/\A[0-9]{1,5}\z/', (string) $value)) {
            return null;
        }
        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /** @return array{port:int,detected:bool,source:string,message:string} */
    private function result(int $port, bool $detected, string $source): array
    {
        return [
            'port' => $port,
            'detected' => $detected,
            'source' => $source,
            'message' => $detected
                ? 'پورت پیشنهادی به‌صورت خودکار از '.$source.' خوانده شد؛ در صورت اعلام مقدار متفاوت از سوی پنل هاست، آن را اصلاح کنید.'
                : 'پورت 3306 فقط مقدار پیش‌فرض رایج است، نه تشخیص قطعی. مقدار اعلام‌شده در پنل هاست یا تنظیمات سرویس پایگاه‌داده را وارد کنید.',
        ];
    }
}
