<?php

declare(strict_types=1);

namespace App\Services\Status;

use App\Database\Database;
use Throwable;

/**
 * Checks what the app needs to serve requests: the database, free disk,
 * writable storage and the email queue. Results hold no paths, versions,
 * hostnames or error messages, so they are safe to show publicly.
 */
final class HealthCheck
{
    public const BACKLOG_MINUTES = 15;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{status: string, checked_at: string, checks: array<string, array<string, mixed>>, system_uptime_seconds: ?int}
     */
    public function run(): array
    {
        $database = $this->database();
        $checks = [
            'app' => ['ok' => true],
            'database' => $database,
            'disk' => $this->disk(),
            'storage' => ['ok' => is_writable(BASE_PATH . '/storage/logs') && is_writable(BASE_PATH . '/storage/private')],
            'email_queue' => $database['ok'] ? $this->emailQueue() : ['ok' => false, 'backlog' => null],
        ];

        return [
            'status' => self::overall($checks),
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'checks' => $checks,
            'system_uptime_seconds' => self::systemUptime(),
        ];
    }

    /**
     * Down when the database or the web check fails; degraded when anything
     * else needs attention; otherwise up.
     *
     * @param array<string, array<string, mixed>> $checks
     */
    public static function overall(array $checks): string
    {
        if (!($checks['database']['ok'] ?? false) || (($checks['web']['ok'] ?? true) === false)) {
            return 'down';
        }

        foreach ($checks as $check) {
            if (($check['ok'] ?? true) === false) {
                return 'degraded';
            }
        }

        return 'up';
    }

    /**
     * Seconds since the server booted, or null where the OS does not say.
     */
    public static function systemUptime(): ?int
    {
        $raw = @file_get_contents('/proc/uptime');

        if (!is_string($raw) || preg_match('/^(\d+)/', $raw, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * @return array{ok: bool, latency_ms: ?int}
     */
    private function database(): array
    {
        $started = hrtime(true);

        try {
            $row = $this->db->selectOne('SELECT 1 AS ok');
            $ok = (int) ($row['ok'] ?? 0) === 1;
        } catch (Throwable) {
            return ['ok' => false, 'latency_ms' => null];
        }

        return ['ok' => $ok, 'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000)];
    }

    /**
     * @return array{ok: bool, free_percent: ?float}
     */
    private function disk(): array
    {
        $free = @disk_free_space(BASE_PATH . '/storage');
        $total = @disk_total_space(BASE_PATH . '/storage');

        if ($free === false || $total === false || $total <= 0) {
            return ['ok' => true, 'free_percent' => null];
        }

        $percent = round($free / $total * 100, 1);

        return ['ok' => $percent >= 10.0, 'free_percent' => $percent];
    }

    /**
     * Emails that should have gone out more than 15 minutes ago (the worker
     * is probably not running) plus emails that failed in the last day.
     *
     * @return array{ok: bool, backlog: ?int}
     */
    private function emailQueue(): array
    {
        try {
            $row = $this->db->selectOne(
                "SELECT COALESCE(SUM(status IN ('pending', 'sending') AND available_at < UTC_TIMESTAMP() - INTERVAL "
                . self::BACKLOG_MINUTES . ' MINUTE), 0) AS late, '
                . "COALESCE(SUM(status = 'failed' AND updated_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY), 0) AS failed "
                . "FROM notification_outbox WHERE status <> 'sent'",
            );
        } catch (Throwable) {
            return ['ok' => false, 'backlog' => null];
        }

        $backlog = (int) ($row['late'] ?? 0) + (int) ($row['failed'] ?? 0);

        return ['ok' => $backlog === 0, 'backlog' => $backlog];
    }
}
