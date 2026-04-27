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
        $pid = getmypid();

        $data = [
            'action'    => $action,
            'progress'  => $progress,
            'timestamp' => time(),
            'pid'       => is_int($pid) ? $pid : 0,
        ];

        file_put_contents($this->filePath, wp_json_encode($data), LOCK_EX);
        $this->pulseLock();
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

        $data['timestamp'] = time();
        $pid = getmypid();
        $data['pid'] = is_int($pid) ? $pid : 0;

        file_put_contents($this->filePath, wp_json_encode($data), LOCK_EX);
        $this->pulseLock();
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

        if (isset($data['pid']) && $data['pid'] > 0 && function_exists('posix_kill') && ! @posix_kill((int) $data['pid'], 0)) {
            return true;
        }

        return false;
    }
}
