<?php

declare(strict_types=1);

namespace App\Http\Controllers\PublicSite;

use App\Core\Response;
use App\Services\Status\HealthCheck;
use App\Services\Status\UptimeHistory;
use Throwable;

/**
 * Public, unauthenticated service status. Shows only up/down state, timings
 * and percentages: no versions, hostnames, paths or error text.
 */
final class StatusController
{
    private const HISTORY_DAYS = 90;
    private const TIMEZONE = 'Africa/Nairobi';

    public function __construct(
        private readonly HealthCheck $health,
        private readonly UptimeHistory $history,
    ) {
    }

    public function health(): Response
    {
        $result = $this->health->run();

        return Response::json([
            'status' => $result['status'],
            'checked_at' => $result['checked_at'],
            'checks' => $result['checks'],
            'system_uptime_seconds' => $result['system_uptime_seconds'],
        ], $result['status'] === 'down' ? 503 : 200)
            ->withHeader('Cache-Control', 'no-store');
    }

    public function show(): Response
    {
        $result = $this->health->run();
        $history = null;

        if ($result['checks']['database']['ok']) {
            try {
                $history = $this->history->summary(self::HISTORY_DAYS, self::TIMEZONE);
            } catch (Throwable) {
                $history = null;
            }
        }

        return Response::html(app('view')->render('public/status.twig', [
            'workspace_name' => (string) config('app.name'),
            'language_urls' => [],
            'locale' => 'en',
            'health' => $result,
            'history' => $history,
            'history_days' => self::HISTORY_DAYS,
            'timezone' => self::TIMEZONE,
            'uptime_text' => self::duration($result['system_uptime_seconds']),
        ]), $result['status'] === 'down' ? 503 : 200)
            ->withHeader('Cache-Control', 'no-store');
    }

    public static function duration(?int $seconds): ?string
    {
        if ($seconds === null) {
            return null;
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0) {
            return sprintf('%d %s, %d %s', $days, $days === 1 ? 'day' : 'days', $hours, $hours === 1 ? 'hour' : 'hours');
        }

        if ($hours > 0) {
            return sprintf('%d %s, %d min', $hours, $hours === 1 ? 'hour' : 'hours', $minutes);
        }

        return sprintf('%d min', $minutes);
    }
}
