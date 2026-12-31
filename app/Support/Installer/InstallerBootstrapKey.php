<?php

namespace App\Support\Installer;

use RuntimeException;

/**
 * Provides one stable encryption key while a fresh install is still being configured.
 * The installer later persists this value as APP_KEY in the protected .env file.
 */
final class InstallerBootstrapKey
{
    public function __construct(private readonly ?string $path = null) {}

    public function get(): string
    {
        $path = $this->path ?? storage_path('framework/install-bootstrap.key');
        $directory = dirname($path);

        if (is_link($directory) || is_link($path)) {
            throw new RuntimeException('The temporary installer key path must not be a symbolic link.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The installer could not create its private bootstrap-key directory.');
        }

        if (is_file($path)) {
            $key = @file_get_contents($path);
            if (is_string($key) && preg_match('/\Abase64:[A-Za-z0-9+\/=]+\z/', trim($key)) === 1) {
                return trim($key);
            }

            throw new RuntimeException('The private installer bootstrap-key file is unreadable or invalid.');
        }

        $key = 'base64:'.base64_encode(random_bytes(32));
        $handle = @fopen($path, 'x+b');
        if ($handle === false) {
            // Another concurrent first request may have created the key. Re-read only that file.
            if (is_file($path) && ! is_link($path)) {
                $existing = @file_get_contents($path);
                if (is_string($existing) && preg_match('/\Abase64:[A-Za-z0-9+\/=]+\z/', trim($existing)) === 1) {
                    return trim($existing);
                }
            }

            throw new RuntimeException('The installer could not securely persist its bootstrap key.');
        }

        try {
            @chmod($path, 0600);
            if (fwrite($handle, $key) !== strlen($key) || ! fflush($handle)) {
                throw new RuntimeException('The installer bootstrap key could not be written completely.');
            }
        } catch (\Throwable $error) {
            fclose($handle);
            @unlink($path);
            throw $error;
        }
        fclose($handle);

        return $key;
    }

    public function forget(): void
    {
        $path = $this->path ?? storage_path('framework/install-bootstrap.key');
        if (is_file($path) && ! is_link($path)) {
            @unlink($path);
        }
    }
}
