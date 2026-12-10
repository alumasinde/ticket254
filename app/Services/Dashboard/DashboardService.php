<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Repositories\DashboardRepository;
use App\Services\Tenants\TenantContext;
use App\Services\Tickets\TicketPresenter;
use App\Support\LocalTime;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

final class DashboardService
{
    public function __construct(private readonly DashboardRepository $repository)
    {
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function data(TenantContext $ctx, array $query = []): array
    {
        $period = $this->period($query, $ctx->timezone);
        $counts = $this->repository->counts($ctx, $period['today_start'], $period['today_end']);
        $resolvedToday = $counts['resolved_today'];
        unset($counts['resolved_today']);

        return [
            'period' => [
                'key' => $period['key'],
                'from' => $this->iso($period['from']),
                'to' => $this->iso($period['to']),
            ],
            'counts' => $counts,
            'resolved_today' => $resolvedToday,
            'avg_resolution_hours' => $this->repository->averageResolutionHours(
                $ctx,
                $period['from'],
                $period['to'],
            ),
            'needs_attention' => array_map(
                fn (array $row): array => TicketPresenter::summary($row) + [
                    'reasons' => $this->reasons($row),
                ],
                $this->repository->needsAttention($ctx),
            ),
            'recent' => array_map(TicketPresenter::summary(...), $this->repository->recent($ctx)),
            'status_segments' => $this->statusSegments($counts),
            'activity' => $this->activity($ctx, $ctx->timezone),
        ];
    }

    /**
     * Donut segments for the queue-by-status panel. The viewBox trick is a
     * radius of ~15.9155 so the circumference is exactly 100 — percentages
     * map straight onto stroke-dasharray.
     *
     * @param array<string, int> $counts
     * @return list<array{code: string, label: string, count: int, pct: float, offset: float}>
     */
    private function statusSegments(array $counts): array
    {
        $defs = [
            'open' => 'Open',
            'assigned' => 'Assigned',
            'in_progress' => 'In progress',
            'pending' => 'Pending',
            'resolved' => 'Resolved',
            'closed' => 'Closed',
        ];

        $total = 0;
        foreach ($defs as $code => $_) {
            $total += $counts[$code] ?? 0;
        }

        if ($total === 0) {
            return [];
        }

        $segments = [];
        $cumulative = 0.0;

        foreach ($defs as $code => $label) {
            $n = $counts[$code] ?? 0;
            if ($n === 0) {
                continue;
            }

            $pct = round($n / $total * 100, 2);
            $offset = 25.0 - $cumulative;
            if ($offset < 0) {
                $offset += 100;
            }

            $segments[] = [
                'code' => $code,
                'label' => $label,
                'count' => $n,
                'pct' => $pct,
                'offset' => round($offset, 2),
            ];
            $cumulative += $pct;
        }

        return $segments;
    }

    /**
     * Tickets created vs resolved per local day over the last 7 days, with
     * bar geometry precomputed for a 350x136 SVG viewBox.
     *
     * @return array{days: list<array<string, mixed>>, max: int}
     */
    private function activity(TenantContext $ctx, string $timezone): array
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Exception) {
            $zone = new DateTimeZone('UTC');
        }

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $zone);
        $start = (new DateTimeImmutable('today', $zone))->modify('-6 days');
        $fromUtc = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $toUtc = $now->setTimezone($utc)->format('Y-m-d H:i:s');

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $start->modify('+' . $i . ' days');
            $days[$day->format('Y-m-d')] = [
                'label' => $day->format('D'),
                'title' => $day->format('D j M'),
                'created' => 0,
                'resolved' => 0,
            ];
        }

        foreach ($this->repository->activityRows($ctx, $fromUtc, $toUtc) as $row) {
            $createdDay = (new DateTimeImmutable($row['created_at'] . ' UTC'))
                ->setTimezone($zone)->format('Y-m-d');
            if (isset($days[$createdDay])) {
                $days[$createdDay]['created']++;
            }

            if ($row['resolved_at'] !== null) {
                $resolvedDay = (new DateTimeImmutable($row['resolved_at'] . ' UTC'))
                    ->setTimezone($zone)->format('Y-m-d');
                if (isset($days[$resolvedDay])) {
                    $days[$resolvedDay]['resolved']++;
                }
            }
        }

        $days = array_values($days);
        $max = 0;
        foreach ($days as $d) {
            $max = max($max, $d['created'], $d['resolved']);
        }

        foreach ($days as $i => &$d) {
            $d['c_x'] = $i * 50 + 7;
            $d['r_x'] = $i * 50 + 28;
            $d['t_x'] = $i * 50 + 25;
            $d['c_h'] = $max > 0 ? round($d['created'] / $max * 96, 1) : 0.0;
            $d['r_h'] = $max > 0 ? round($d['resolved'] / $max * 96, 1) : 0.0;
            $d['c_y'] = round(104 - $d['c_h'], 1);
            $d['r_y'] = round(104 - $d['r_h'], 1);
        }
        unset($d);

        return ['days' => $days, 'max' => $max];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{key: string, from: string, to: string, today_start: string, today_end: string}
     */
    private function period(array $query, string $timezone): array
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Exception) {
            $zone = new DateTimeZone('UTC');
        }

        $today = new DateTimeImmutable('today', $zone);
        $now = new DateTimeImmutable('now', $zone);
        $fromInput = isset($query['from']) ? (string) $query['from'] : '';
        $toInput = isset($query['to']) ? (string) $query['to'] : '';
        $key = (string) ($query['period'] ?? '7d');

        if ($fromInput !== '' || $toInput !== '') {
            $from = LocalTime::filterBoundary($fromInput === '' ? $today->format('Y-m-d') : $fromInput, $timezone);
            $to = LocalTime::filterBoundary($toInput === '' ? $now->format('Y-m-d') : $toInput, $timezone, true);
            $key = 'custom';
        } else {
            $days = match ($key) {
                'today' => 0,
                '30d' => 30,
                default => 7,
            };

            if ($key === 'today') {
                $from = $today->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $to = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $key = 'today';
            } else {
                $start = $today->modify('-' . $days . ' days');
                $from = $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $to = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $key = $days === 30 ? '30d' : '7d';
            }
        }

        $from = $from ?? $today->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $to = $to ?? $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        if (strcmp($from, $to) > 0) {
            [$from, $to] = [$to, $from];
        }

        $tomorrow = $today->modify('+1 day');

        return [
            'key' => $key,
            'from' => $from,
            'to' => $to,
            'today_start' => $today->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'today_end' => $tomorrow->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function reasons(array $row): array
    {
        $reasons = [];
        $due = $row['due_at'] ?? null;

        if ($due !== null && (int) ($row['status_terminal'] ?? 0) === 0) {
            $timestamp = strtotime((string) $due . ' UTC');

            if ($timestamp !== false && $timestamp < time()) {
                $reasons[] = 'overdue';
            }
        }

        if (($row['assigned_user_id'] ?? null) === null) {
            $reasons[] = 'unassigned';
        }

        if (($row['first_response_at'] ?? null) === null) {
            $created = strtotime((string) ($row['created_at'] ?? '') . ' UTC');

            if ($created !== false && $created < time() - 4 * 3600) {
                $reasons[] = 'no_first_response';
            }
        }

        return $reasons;
    }

    private function iso(string $utc): string
    {
        $timestamp = strtotime($utc . ' UTC');

        return $timestamp === false ? $utc : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
