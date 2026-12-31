<?php

namespace App\Support\Installer;

use RuntimeException;

class EnvironmentFile
{
    public function __construct(private readonly ?string $environmentPath = null) {}

    public function path(): string
    {
        return $this->environmentPath ?? base_path('.env');
    }

    /** @param array<string, string> $values */
    public function write(array $values): void
    {
        $path = $this->path();

        if (is_link($path)) {
            throw new RuntimeException('The .env file must not be a symbolic link during installation.');
        }

        if (is_file($path)) {
            if (! is_writable($path)) {
                throw new RuntimeException('The .env file is not writable by the PHP process.');
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('The .env file could not be read.');
            }
        } else {
            $example = base_path('.env.example');
            if (! is_file($example) || ! is_readable($example) || ! is_writable(dirname($path))) {
                throw new RuntimeException('Create a writable .env from .env.example before continuing.');
            }
            $contents = (string) file_get_contents($example);
        }

        $replacements = [];
        foreach ($values as $key => $value) {
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', $key) || preg_match('/[\r\n\x00]/', $value)) {
                throw new RuntimeException('An installation setting has an invalid format.');
            }
            $replacements[$key] = $key.'="'.$this->escape($value).'"';
        }

        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        $seen = [];
        $output = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $matches) && array_key_exists($matches[1], $replacements)) {
                $key = $matches[1];
                if (! isset($seen[$key])) {
                    $output[] = $replacements[$key];
                    $seen[$key] = true;
                }

                continue;
            }
            $output[] = $line;
        }

        foreach ($replacements as $key => $line) {
            if (! isset($seen[$key])) {
                $output[] = $line;
            }
        }

        $temporary = $path.'.install-'.bin2hex(random_bytes(6));
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new RuntimeException('A secure temporary .env file could not be created.');
        }

        try {
            if (! chmod($temporary, 0600)) {
                throw new RuntimeException('The temporary .env file permissions could not be secured.');
            }
            $contents = implode(PHP_EOL, $output).PHP_EOL;
            $written = fwrite($handle, $contents);
            if ($written !== strlen($contents) || ! fflush($handle)) {
                throw new RuntimeException('The .env file could not be written completely.');
            }
        } catch (\Throwable $error) {
            fclose($handle);
            @unlink($temporary);
            throw $error;
        }
        fclose($handle);

        if (! @rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('The new .env file could not be installed atomically.');
        }
        @chmod($path, 0600);
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value);
    }
}
