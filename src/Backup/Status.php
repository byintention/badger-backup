<?php

declare(strict_types=1);

namespace BackupBadger\Backup;

use BackupBadger\Storage\Path;

final class Status
{
    private const int DEFAULT_STALE_MAX_AGE = 28800; // 8h — align with long runs; lock is refreshed on progress

    private readonly string $filePath;

    public function __construct(
        private readonly string $scheduleId,
        private readonly ?\Closure $onHeartbeat = null,
    ) {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $scheduleId);
        $this->filePath = Path::backupDir() . '/.backup-status-' . $safeId . '.json';
    }

    public function update(string $action, int $progress = 0): void
    {
        $this->persist([
            'action'   => $action,
            'progress' => $progress,
        ]);
    }

    /**
     * Refresh timestamp (and lock TTL) without changing the displayed step — e.g. during long zip passes.
     */
    public function heartbeat(): void
    {
        $data = $this->read();

        if ($data === null) {
            return;
        }

        $this->persist($data);
    }

    /**
     * SIGTERM the backup worker only if the PID still looks like this PHP process.
     */
    public function terminateBackupProcess(): bool
    {
        $data = $this->read();

        if ($data === null) {
            return false;
        }

        $pid = (int) ($data['pid'] ?? 0);

        if ($pid <= 1 || ! function_exists('posix_kill')) {
            return false;
        }

        if (! @posix_kill($pid, 0)) {
            return false;
        }

        if (! self::cmdlineLooksLikePhp($pid)) {
            return false;
        }

        $expected = $data['proc_start'] ?? null;

        if (is_string($expected) && $expected !== '') {
            $actual = self::linuxProcessStartToken($pid);

            if ($actual === null || $actual !== $expected) {
                return false;
            }
        }

        return @posix_kill($pid, 15);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(array $data): void
    {
        $pid = getmypid();
        $pid = is_int($pid) ? $pid : 0;

        $data['timestamp'] = time();
        $data['pid'] = $pid;

        if ($pid > 1) {
            $token = self::linuxProcessStartToken($pid);

            if ($token !== null) {
                $data['proc_start'] = $token;
            }
        }

        file_put_contents($this->filePath, wp_json_encode($data), LOCK_EX);
        $this->pulseLock();
    }

    private static function cmdlineLooksLikePhp(int $pid): bool
    {
        $cmd = @file_get_contents('/proc/' . $pid . '/cmdline');

        if ($cmd === false || $cmd === '') {
            return false;
        }

        return str_contains(strtolower(str_replace("\0", ' ', $cmd)), 'php');
    }

    private static function linuxProcessStartToken(int $pid): ?string
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');

        if ($stat === false) {
            return null;
        }

        $rparen = strrpos($stat, ')');

        if ($rparen === false) {
            return null;
        }

        $fields = explode(' ', trim(substr($stat, $rparen + 1)));

        return $fields[19] ?? null;
    }

    private function pulseLock(): void
    {
        if ($this->onHeartbeat !== null) {
            ($this->onHeartbeat)();
        }
    }

    /**
     * @return array{action: string, progress: int, timestamp: int, pid: int}|null
     */
    public function read(): ?array
    {
        if (! file_exists($this->filePath)) {
            return null;
        }

        $contents = file_get_contents($this->filePath);

        if ($contents === false || $contents === '') {
            return null;
        }

        $data = json_decode($contents, associative: true);

        if (! is_array($data) || ! isset($data['action'], $data['timestamp'])) {
            return null;
        }

        return $data;
    }

    public function clear(): void
    {
        if (file_exists($this->filePath)) {
            unlink($this->filePath);
        }
    }

    /**
     * Whether the backup process that wrote this status is still alive.
     */
    public function isStale(?int $maxAgeSeconds = null): bool
    {
        $maxAgeSeconds ??= self::DEFAULT_STALE_MAX_AGE;

        $data = $this->read();

        if ($data === null) {
            return true;
        }

        if ((time() - $data['timestamp']) > $maxAgeSeconds) {
            return true;
        }

        if (isset($data['pid']) && $data['pid'] > 0 && function_exists('posix_kill')) {
            $pid = (int) $data['pid'];

            if (! @posix_kill($pid, 0)) {
                return true;
            }

            $expected = $data['proc_start'] ?? null;

            if (is_string($expected) && $expected !== '') {
                $actual = self::linuxProcessStartToken($pid);

                if ($actual === null || $actual !== $expected) {
                    return true;
                }
            }
        }

        return false;
    }
}
