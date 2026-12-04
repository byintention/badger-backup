<?php

declare(strict_types=1);

namespace BackupBadger\Admin;

use BackupBadger\Backup\BackupType;
use BackupBadger\Integration\SimpleHistory\SimpleHistoryLog;
use BackupBadger\Log\Logger;
use BackupBadger\Schedule\Frequency;
use BackupBadger\Schedule\Schedule;
use BackupBadger\Schedule\ScheduleRegistry;
use BackupBadger\Storage\DownloadLink;
use BackupBadger\Storage\Path;

final class Actions
{
    private const string CAPABILITY = 'manage_options';
    private const string NONCE_FIELD = 'badgerbackup_nonce';

    public function register(): void
    {
        add_action('admin_post_badgerbackup_run', $this->handleRun(...));
        add_action('admin_post_badgerbackup_cancel', $this->handleCancel(...));
        add_action('admin_post_badgerbackup_download', $this->handleDownload(...));
        add_action('admin_post_badgerbackup_delete_backup', $this->handleDeleteBackup(...));
        add_action('admin_post_badgerbackup_save_schedule', $this->handleSaveSchedule(...));
        add_action('admin_post_badgerbackup_delete_schedule', $this->handleDeleteSchedule(...));

        add_action('wp_ajax_badgerbackup_run_async', $this->handleRunAsync(...));
        add_action('wp_ajax_badgerbackup_delete_backup_ajax', $this->handleDeleteBackupAjax(...));
        add_action('wp_ajax_badgerbackup_delete_schedule_ajax', $this->handleDeleteScheduleAjax(...));
        add_action('wp_ajax_badgerbackup_get_schedule_status', $this->handleGetScheduleStatus(...));
        add_filter('heartbeat_received', $this->heartbeatReceived(...), 10, 2);
    }

    /**
     * "Run Now" without JS — close the browser request, then run in this process.
     * JS uses badgerbackup_run_async instead.
     */
    private function handleRun(): void
    {
        $this->verifyRequest('badgerbackup_run_schedule');

        $scheduleId = $this->requireScheduleId();

        $registry = new ScheduleRegistry();
        $schedule = $registry->get($scheduleId);

        if ($schedule === null) {
            $this->redirectWithError('Schedule not found.');
            return;
        }

        if ($schedule->isRunning()) {
            $this->redirectWithNotice('A backup is already running for this schedule.');
            return;
        }

        $this->finishBrowserThen(function () use ($schedule): void {
            $schedule->run();
        }, 'Backup started.');
    }

    /**
     * The async AJAX handler that actually runs the backup.
     */
    private function handleRunAsync(): void
    {
        check_ajax_referer('badgerbackup_run_async');

        if (! current_user_can(self::CAPABILITY)) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $scheduleId = sanitize_text_field($_POST['schedule_id'] ?? '');

        if ($scheduleId === '') {
            wp_send_json_error(['message' => 'Missing schedule ID'], 400);
        }

        $schedule = (new ScheduleRegistry())->get($scheduleId);

        if ($schedule === null) {
            wp_send_json_error(['message' => 'Schedule not found'], 404);
        }

        Logger::info('run_async.received', [
            'schedule_id' => $scheduleId,
            'user_id' => (int) get_current_user_id(),
        ]);

        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        set_time_limit(0);

        // Flush response so the spawning request returns immediately
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }

        if (! headers_sent()) {
            header('Content-Type: application/json; charset=' . get_option('blog_charset'));
            header('Connection: close');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $payload = wp_json_encode(['success' => true, 'started' => true]);
        if ($payload === false) {
            $payload = '{"success":true,"started":true}';
        }

        if (! headers_sent()) {
            header('Content-Length: ' . strlen($payload));
        }

        echo $payload;

        if (function_exists('flush')) {
            flush();
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $result = $schedule->run();

        if ($result !== null) {
            Logger::info('run_async.done', [
                'schedule_id' => $scheduleId,
                'file' => basename($result),
            ]);
        }

        exit;
    }

    /**
     * Poll endpoint for hosts where Heartbeat is blocked/slow.
     * Returns running status and refreshed backups table HTML.
     */
    private function handleGetScheduleStatus(): void
    {
        check_ajax_referer('badgerbackup_ajax');

        if (! current_user_can(self::CAPABILITY)) {
            wp_send_json_error(['message' => 'Unauthorized.'], 403);
        }

        $scheduleId = sanitize_text_field($_POST['schedule_id'] ?? '');

        if ($scheduleId === '') {
            wp_send_json_error(['message' => 'Missing schedule ID.'], 400);
        }

        $registry = new ScheduleRegistry();
        $schedule = $registry->get($scheduleId);

        if ($schedule === null) {
            wp_send_json_error(['message' => 'Schedule not found.'], 404);
        }

        $backups = $schedule->backups();
        $backupType = $schedule->type();

        ob_start();
        require __DIR__ . '/views/backups-table.php';
        $backupsHtml = (string) ob_get_clean();

        wp_send_json_success([
            'running' => $schedule->isRunning(),
            'status'  => $schedule->status(),
            'backups_html' => $backupsHtml,
        ]);
    }

    private function handleCancel(): void
    {
        $this->verifyRequest('badgerbackup_cancel_schedule');

        $scheduleId = $this->requireScheduleId();

        $status = new \BackupBadger\Backup\Status($scheduleId);
        $status->terminateBackupProcess();

        $status->clear();
        delete_transient('badgerbackup_running_' . $scheduleId);

        $this->redirect('Backup cancelled.');
    }

    private function handleDownload(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Invalid request method.', 'Download Error', ['response' => 405, 'back_link' => true]);
        }

        $this->verifyRequest('badgerbackup_download_backup');

        $filename = isset($_POST['file']) ? (string) wp_unslash($_POST['file']) : '';

        $realPath = Path::validateBackupPath($filename);

        if ($realPath === null) {
            wp_die('Invalid backup file.', 'Download Error', ['response' => 403, 'back_link' => true]);
        }

        SimpleHistoryLog::logBackupDownload(basename($realPath), $realPath);

        $url = DownloadLink::issue($realPath);

        if ($url !== null && $this->handOffDownload($url, $realPath)) {
            return;
        }

        if ($url !== null) {
            DownloadLink::revoke($realPath);
        }

        $this->streamBackupFile($realPath);
    }

    /**
     * Ask the web server to send the published file. LiteSpeed otherwise rejects
     * a large PHP body with 413 Request Entity Too Large.
     */
    private function handOffDownload(string $url, string $realPath): bool
    {
        $uri = DownloadLink::internalUri($url);

        if ($uri === null) {
            return false;
        }

        if (DownloadLink::prefersInternalRedirect()) {
            $this->discardOutputBuffers();
            nocache_headers();

            $safeFilename = str_replace(['"', "\r", "\n"], '', basename($realPath));
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
            header('X-LiteSpeed-Location: ' . $uri);
            header('X-Accel-Buffering: no');
            exit;
        }

        if (wp_validate_redirect($url, '') !== $url) {
            return false;
        }

        $this->discardOutputBuffers();
        nocache_headers();

        if (! wp_safe_redirect($url, 303)) {
            return false;
        }

        exit;
    }

    /**
     * Stream a backup without buffering so large archives are not truncated
     * (hosts often sit around a 512M PHP memory / FastCGI temp-file cap).
     * Used when a static handoff cannot be published.
     */
    private function streamBackupFile(string $realPath): void
    {
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        set_time_limit(0);

        if (function_exists('session_write_close')) {
            session_write_close();
        }

        $this->discardOutputBuffers();

        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
            @apache_setenv('no-brotli', '1');
        }

        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', 'Off');
        @ini_set('implicit_flush', '1');

        $mimeType = match (true) {
            str_ends_with(strtolower($realPath), '.sql.gz') => 'application/octet-stream',
            str_ends_with(strtolower($realPath), '.sql') => 'application/sql',
            default => 'application/zip',
        };
        $safeFilename = str_replace(['"', "\r", "\n"], '', basename($realPath));
        $fileSize = filesize($realPath);

        nocache_headers();
        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('Content-Encoding: identity');
        header('X-Accel-Buffering: no');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        if (is_int($fileSize) && $fileSize > 0) {
            header('Content-Length: ' . (string) $fileSize);
        }

        $handle = fopen($realPath, 'rb');

        if ($handle === false) {
            wp_die('Could not read backup file.', 'Download Error', ['response' => 500, 'back_link' => true]);
        }

        while (! feof($handle)) {
            $chunk = fread($handle, 1024 * 1024);

            if ($chunk === false || $chunk === '') {
                break;
            }

            echo $chunk;

            if (ob_get_level() > 0) {
                ob_flush();
            }

            flush();
        }

        fclose($handle);
        exit;
    }

    private function discardOutputBuffers(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    private function handleDeleteBackup(): void
    {
        $this->verifyRequest('badgerbackup_delete_backup');

        $filename = isset($_REQUEST['file']) ? (string) wp_unslash($_REQUEST['file']) : '';

        $realPath = Path::validateBackupPath($filename);

        if ($realPath === null) {
            $this->redirectWithError('Invalid backup file.');
            return;
        }

        if (Path::secureDelete($realPath)) {
            $this->redirect('Backup deleted.');
        } else {
            $this->redirectWithError('Could not delete the backup file.');
        }
    }

    private function handleSaveSchedule(): void
    {
        $this->verifyRequest('badgerbackup_save_schedule');

        $scheduleId = sanitize_text_field($_POST['schedule_id'] ?? '');

        $type = BackupType::tryFrom(sanitize_text_field($_POST['type'] ?? ''));
        $frequency = Frequency::tryFrom(sanitize_text_field($_POST['frequency'] ?? ''));
        $maxBackups = absint($_POST['max_backups'] ?? 3);

        if ($type === null || $frequency === null) {
            $this->redirectWithError('Invalid schedule settings.');
            return;
        }

        $maxBackups = max(1, min(100, $maxBackups));

        $startTime = sanitize_text_field($_POST['start_time'] ?? '00:00');
        if (! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $startTime)) {
            $startTime = '00:00';
        }

        $startDay = match (true) {
            in_array($frequency, [Frequency::Weekly, Frequency::Fortnightly], true)
                => max(1, min(7, absint($_POST['start_day_dow'] ?? 1))),
            $frequency === Frequency::Monthly
                => max(1, min(28, absint($_POST['start_day_dom'] ?? 1))),
            default => 0,
        };

        $rawExcludes = sanitize_textarea_field($_POST['excludes'] ?? '');
        $excludeRules = array_filter(
            array_map('trim', explode("\n", $rawExcludes)),
            static fn (string $line): bool => $line !== '',
        );

        if ($scheduleId !== '') {
            $schedule = new Schedule($scheduleId);
            $schedule->setType($type);
            $schedule->setFrequency($frequency);
            $schedule->setMaxBackups($maxBackups);
            $schedule->setStartTime($startTime);
            $schedule->setStartDay($startDay);
            $schedule->setExcludeRules(array_values($excludeRules));
        } else {
            Schedule::create($type, $frequency, $maxBackups, array_values($excludeRules), $startTime, $startDay);
        }

        $this->redirect('Schedule saved.');
    }

    private function handleDeleteSchedule(): void
    {
        $this->verifyRequest('badgerbackup_delete_schedule');

        $scheduleId = $this->requireScheduleId();

        $schedule = (new ScheduleRegistry())->get($scheduleId);

        if ($schedule === null) {
            $this->redirectWithError('Schedule not found.');
            return;
        }

        $schedule->delete();

        $this->redirect('Schedule deleted.');
    }

    private function handleDeleteBackupAjax(): void
    {
        check_ajax_referer('badgerbackup_ajax');

        if (! current_user_can(self::CAPABILITY)) {
            wp_send_json_error(['message' => 'Unauthorized.'], 403);
        }

        $filename = isset($_POST['file']) ? (string) wp_unslash($_POST['file']) : '';
        $realPath = Path::validateBackupPath($filename);

        if ($realPath === null) {
            wp_send_json_error(['message' => 'Invalid backup file.']);
            return;
        }

        if (Path::secureDelete($realPath)) {
            wp_send_json_success(['message' => 'Backup deleted.']);
        } else {
            wp_send_json_error(['message' => 'Could not delete the backup file.']);
        }
    }

    private function handleDeleteScheduleAjax(): void
    {
        check_ajax_referer('badgerbackup_ajax');

        if (! current_user_can(self::CAPABILITY)) {
            wp_send_json_error(['message' => 'Unauthorized.'], 403);
        }

        $scheduleId = sanitize_text_field($_POST['schedule_id'] ?? '');

        if ($scheduleId === '') {
            wp_send_json_error(['message' => 'Missing schedule ID.']);
            return;
        }

        $schedule = (new ScheduleRegistry())->get($scheduleId);

        if ($schedule === null) {
            wp_send_json_error(['message' => 'Schedule not found.'], 404);
            return;
        }

        $schedule->delete();

        wp_send_json_success(['message' => 'Schedule deleted.']);
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function heartbeatReceived(array $response, array $data): array
    {
        if (! isset($data['badgerbackup_schedule_id'])) {
            return $response;
        }

        if (! current_user_can(self::CAPABILITY)) {
            return $response;
        }

        $scheduleId = sanitize_text_field($data['badgerbackup_schedule_id']);
        $schedule = new Schedule($scheduleId);

        $response['badgerbackup_status'] = [
            'running' => $schedule->isRunning(),
            'status'  => $schedule->status(),
        ];

        return $response;
    }

    private function verifyRequest(string $nonceAction): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to perform this action.', 'Unauthorized', ['response' => 403, 'back_link' => true]);
        }

        $nonceValue = $_REQUEST[self::NONCE_FIELD] ?? $_REQUEST['_wpnonce'] ?? '';

        if (! wp_verify_nonce($nonceValue, $nonceAction)) {
            wp_die('Security check failed. Please try again.', 'Nonce Verification Failed', ['response' => 403, 'back_link' => true]);
        }
    }

    private function requireScheduleId(): string
    {
        $id = sanitize_text_field($_REQUEST['schedule_id'] ?? '');

        if ($id === '') {
            wp_die('Missing schedule ID.', 'Bad Request', ['response' => 400, 'back_link' => true]);
        }

        return $id;
    }

    private function redirect(string $message = ''): void
    {
        $url = $this->backUrl();

        if ($message !== '') {
            $url = add_query_arg('badgerbackup_message', urlencode($message), $url);
        }

        wp_safe_redirect($url);
        exit;
    }

    private function redirectWithError(string $message): void
    {
        $url = add_query_arg('badgerbackup_error', urlencode($message), $this->backUrl());
        wp_safe_redirect($url);
        exit;
    }

    private function redirectWithNotice(string $message): void
    {
        $url = add_query_arg('badgerbackup_notice', urlencode($message), $this->backUrl());
        wp_safe_redirect($url);
        exit;
    }

    /**
     * Send the browser away, then keep working in this PHP process.
     * Avoids a second HTTP hop that forwarded auth cookies with TLS verify off.
     *
     * @param callable():void $then
     */
    private function finishBrowserThen(callable $then, string $message): void
    {
        $url = $this->backUrl();

        if ($message !== '') {
            $url = add_query_arg('badgerbackup_message', urlencode($message), $url);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        set_time_limit(0);

        if (! headers_sent()) {
            nocache_headers();
            header('Location: ' . $url, true, 302);
            header('Connection: close');
            header('Content-Length: 0');
        }

        if (function_exists('flush')) {
            flush();
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $then();
        exit;
    }

    private function backUrl(): string
    {
        return admin_url('tools.php?page=badgerbackup');
    }
}
