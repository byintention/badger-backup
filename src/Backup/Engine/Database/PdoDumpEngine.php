<?php

declare(strict_types=1);

namespace BackupBadger\Backup\Engine\Database;

use BackupBadger\Backup\Engine\EngineException;
use BackupBadger\Backup\Engine\EngineInterface;
use Druidfi\Mysqldump\Mysqldump;

final class PdoDumpEngine implements EngineInterface
{
    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $errors = [];

    public function backup(string $outputPath): string
    {
        $this->warnings = [];
        $this->errors = [];

        try {
            $dsn = $this->buildDsn();
            $dump = new Mysqldump($dsn, DB_USER, DB_PASSWORD, [
                'add-drop-table'     => true,
                'single-transaction' => true,
                'lock-tables'        => false,
                'routines'           => true,
                'skip-dump-date'     => false,
                'add-locks'          => true,
                'extended-insert'    => true,
                'disable-keys'       => true,
            ]);

            $dump->start($outputPath);
        } catch (\Throwable $e) {
            $this->errors[] = 'PDO database dump failed';
            $this->cleanup($outputPath);

            error_log('BadgerBackup PdoDumpEngine error: ' . $e->getMessage());

            throw new EngineException('PDO database dump failed', previous: $e);
        }

        if (! $this->verify($outputPath)) {
            $this->errors[] = 'PDO database dump file is empty or missing';
            $this->cleanup($outputPath);
            throw new EngineException('PDO database dump file is empty or missing');
        }

        return $outputPath;
    }

    public function verify(string $filePath): bool
    {
        return file_exists($filePath) && filesize($filePath) > 0;
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public static function isAvailable(): bool
    {
        if (! extension_loaded('pdo') || ! extension_loaded('pdo_mysql')) {
            return false;
        }

        return class_exists(Mysqldump::class);
    }

    private function buildDsn(): string
    {
        $host = DB_HOST;
        $port = null;
        $socket = null;

        if (str_contains($host, ':')) {
            [$host, $portOrSocket] = explode(':', $host, 2);
            if (str_starts_with($portOrSocket, '/')) {
                $socket = $portOrSocket;
            } else {
                $port = $portOrSocket;
            }
        }

        $dsn = 'mysql:host=' . $host . ';dbname=' . DB_NAME;

        if ($port !== null) {
            $dsn .= ';port=' . $port;
        }

        if ($socket !== null) {
            $dsn .= ';unix_socket=' . $socket;
        }

        $charset = defined('DB_CHARSET') && DB_CHARSET !== '' ? DB_CHARSET : 'utf8mb4';
        $dsn .= ';charset=' . $charset;

        return $dsn;
    }

    private function cleanup(string $path): void
    {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}
