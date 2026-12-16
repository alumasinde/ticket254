<?php

declare(strict_types=1);

namespace App\Services\Status;

use App\Database\Database;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Stores scheduled health checks and summarises them for /status.
 *
 * When the database itself is down a check cannot be stored, so it is kept
 * in storage/private/uptime-unrecorded.jsonl and written on the next run
 * that reaches the database.
 */
final class UptimeHistory
{
    public const KEEP_DAYS = 120;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{status: string, checked_at: string, checks: array<string, array<string, mixed>>} $result
     */
    public function record(array $result): void
    {
        $row = [
            'checked_at' => gmdate('Y-m-d H:i:s', strtotime($result['checked_at']) ?: time()),
            'status' => $result['status'],
            'web_ok' => isset($result['checks']['web']) ? (int) (bool) $result['checks']['web']['ok'] : null,
            'web_ms' => $result['checks']['web']['latency_ms'] ?? null,
            'db_ok' => (int) (bool) ($result['checks']['database']['ok'] ?? false),
            'db_ms' => $result['checks']['database']['latency_ms'] ?? null,
            'disk_free_pct' => $result['checks']['disk']['free_percent'] ?? null,
            'email_backlog' => $result['checks']['email_queue']['backlog'] ?? null,
        ];

        try {
            $this->flushUnrecorded();
            $this->db->table('uptime_checks')->insert($row);
        } catch (Throwable) {
            @file_put_contents(self::unrecordedPath(), json_encode($row) . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }

    public function prune(): int
    {
        return $this->db->statement(
            'DELETE FROM uptime_checks WHERE checked_at < UTC_TIMESTAMP() - INTERVAL ' . self::KEEP_DAYS . ' DAY',
        )->rowCount();
    }

    /**
     * One entry per day, oldest first, in the given time zone.
     *
     * @return array{days: list<array{date: string, total: int, up: int, degraded: int, down: int, percent: ?float}>, percent: ?float, checks: int, last_down: ?string}
     */
    public function summary(int $days, string $timezone, ?int $now = null): array
    {
        $zone = new DateTimeZone($timezone);
        $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($zone)->setTime(0, 0);
        $start = $today->modify('-' . ($days - 1) . ' days');
        $offset = $zone->getOffset($today);

        $rows = $this->db->select(
            'SELECT DATE(checked_at + INTERVAL ? SECOND) AS day, COUNT(*) AS total, '
            . "SUM(status = 'up') AS up, SUM(status = 'degraded') AS degraded, SUM(status = 'down') AS down "
            . 'FROM uptime_checks WHERE checked_at >= ? GROUP BY day',
            [$offset, $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(string) $row['day']] = $row;
        }

        $list = [];
        $total = 0;
        $available = 0;

        for ($i = 0; $i < $days; $i++) {
            $date = $start->modify('+' . $i . ' days')->format('Y-m-d');
            $row = $byDay[$date] ?? null;
            $dayTotal = (int) ($row['total'] ?? 0);
            $up = (int) ($row['up'] ?? 0);
            $degraded = (int) ($row['degraded'] ?? 0);
            $down = (int) ($row['down'] ?? 0);
            $total += $dayTotal;
            $available += $up + $degraded;
            $list[] = [
                'date' => $date,
                'total' => $dayTotal,
                'up' => $up,
                'degraded' => $degraded,
                'down' => $down,
                'percent' => $dayTotal === 0 ? null : round(($up + $degraded) / $dayTotal * 100, 2),
            ];
        }

        $lastDown = $this->db->selectOne(
            "SELECT MAX(checked_at) AS at FROM uptime_checks WHERE status = 'down' AND checked_at >= ?",
            [$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        )['at'] ?? null;

        return [
            'days' => $list,
            'percent' => $total === 0 ? null : round($available / $total * 100, 2),
            'checks' => $total,
            'last_down' => $lastDown === null ? null : (string) $lastDown,
        ];
    }

    private function flushUnrecorded(): void
    {
        $path = self::unrecordedPath();

        if (!is_file($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        foreach ($lines as $line) {
            $row = json_decode($line, true);

            if (is_array($row) && isset($row['checked_at'], $row['status'])) {
                $this->db->table('uptime_checks')->insert($row);
            }
        }

        @unlink($path);
    }

    private static function unrecordedPath(): string
    {
        return BASE_PATH . '/storage/private/uptime-unrecorded.jsonl';
    }
}
