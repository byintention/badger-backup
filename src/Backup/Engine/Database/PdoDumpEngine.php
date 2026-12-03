<?php

declare(strict_types=1);

namespace BackupBadger\Backup\Engine\Database;

use BackupBadger\Backup\Engine\EngineException;
use BackupBadger\Backup\Engine\EngineInterface;
use BackupBadger\Backup\Status;
use BackupBadger\Log\Logger;
use BackupBadger\Storage\Path;
use Druidfi\Mysqldump\Mysqldump;

final class PdoDumpEngine implements EngineInterface
{
    private const string EXTENSION_SQL = '.sql';
    private const string EXTENSION_SQL_GZ = '.sql.gz';

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly ?Status $status = null,
    ) {}

    public function backup(string $outputPath): string
    {
        $this->warnings = [];
        $this->errors = [];

        $useGzip = self::willUseGzipForPath($outputPath);

        if (self::gzipRequested() && ! self::gzipAvailable()) {
            $this->warnings[] = 'Gzip compression is not available (zlib/gzopen missing). Database dump saved uncompressed.';
        }

        try {
            $dsn = $this->buildDsn();
            $settings = [
                'add-drop-table'     => true,
                'single-transaction' => true,
                'lock-tables'        => false,
                'routines'           => true,
                'skip-dump-date'     => false,
                'add-locks'          => true,
                'extended-insert'    => true,
                'disable-keys'       => true,
            ];

            if ($useGzip) {
                $settings['compress'] = 'Gzip';
            }

            Logger::info('db.dump.start', [
                'output' => basename($outputPath),
                'gzip'   => $useGzip,
                'dsn'    => preg_replace('/;charset=.*/', '', $dsn) ?: $dsn,
            ]);

            $dump = new Mysqldump($dsn, DB_USER, DB_PASSWORD, $settings);

            if ($this->status !== null) {
                $status = $this->status;

                $dump->setInfoHook(function (string $object, array $info) use ($status): void {
                    $tableName = $info['name'] ?? '';

                    if (($info['completed'] ?? false) === true) {
                        $status->update('Creating database backup — ' . $tableName, -1);
                    } else {
                        $status->heartbeat();
                    }
                });
            }

            $dump->start($outputPath);
        } catch (\Throwable $e) {
            $this->errors[] = 'PDO database dump failed';
            $this->cleanup($outputPath);

            $message = Path::redactBackupDir($e->getMessage());
            error_log('BadgerBackup PdoDumpEngine error: ' . $message);
            Logger::error('db.dump.error', [
                'output' => basename($outputPath),
                'error'  => $message,
                'class'  => $e::class,
            ]);

            throw new EngineException('PDO database dump failed', previous: $e);
        }

        if (! $this->verify($outputPath)) {
            $this->errors[] = 'PDO database dump file is empty or missing';
            $this->cleanup($outputPath);
            Logger::error('db.dump.verify_failed', ['output' => basename($outputPath)]);
            throw new EngineException('PDO database dump file is empty or missing');
        }

        Logger::info('db.dump.done', [
            'output' => basename($outputPath),
            'bytes'  => filesize($outputPath) ?: 0,
            'gzip'   => $useGzip,
        ]);

        return $outputPath;
    }

    public function verify(string $filePath): bool
    {
        return file_exists($filePath) && filesize($filePath) > 0;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return list<string> */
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

    public static function gzipAvailable(): bool
    {
        return function_exists('gzopen');
    }

    public static function gzipRequested(): bool
    {
        return (bool) apply_filters('badgerbackup_database_gzip', true);
    }

    public static function useGzip(): bool
    {
        return self::gzipRequested() && self::gzipAvailable();
    }

    /** Filename suffix for a new database dump (e.g. `.sql.gz` or `.sql`). */
    public static function databaseDumpExtension(): string
    {
        return self::useGzip() ? self::EXTENSION_SQL_GZ : self::EXTENSION_SQL;
    }

    public static function isGzipDumpPath(string $path): bool
    {
        return str_ends_with(strtolower($path), self::EXTENSION_SQL_GZ);
    }

    private static function willUseGzipForPath(string $outputPath): bool
    {
        if (self::isGzipDumpPath($outputPath)) {
            return self::gzipAvailable();
        }

        return self::useGzip();
    }

    private function countTables(): int
    {
        try {
            $dsn = $this->buildDsn();
            $pdo = new \PDO($dsn, DB_USER, DB_PASSWORD, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $stmt = $pdo->query('SHOW TABLES');

            return $stmt !== false ? $stmt->rowCount() : 0;
        } catch (\Throwable) {
            return 0;
        }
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
