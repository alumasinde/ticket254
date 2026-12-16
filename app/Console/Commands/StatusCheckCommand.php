<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Command;
use App\Services\Status\HealthCheck;
use App\Services\Status\UptimeHistory;

/**
 * Run from cron every 5 minutes. Checks the app from the inside and, unless
 * --no-web is given, loads APP_URL/health over HTTP the way a visitor would,
 * then stores the result for the /status history.
 */
final class StatusCheckCommand extends Command
{
    public function __construct(
        private readonly HealthCheck $health,
        private readonly UptimeHistory $history,
    ) {
    }

    public function name(): string
    {
        return 'status:check';
    }

    public function description(): string
    {
        return 'Record one uptime check for /status (cron: every 5 minutes; --no-web skips the HTTP check).';
    }

    public function handle(array $arguments): int
    {
        $result = $this->health->run();

        if (!in_array('--no-web', $arguments, true)) {
            $result['checks']['web'] = $this->web();
            $result['status'] = HealthCheck::overall($result['checks']);
        }

        $this->history->record($result);

        if (random_int(1, 50) === 1) {
            $this->history->prune();
        }

        fwrite(STDOUT, sprintf(
            "status=%s database=%s web=%s\n",
            $result['status'],
            $result['checks']['database']['ok'] ? 'ok' : 'down',
            isset($result['checks']['web']) ? ($result['checks']['web']['ok'] ? 'ok' : 'down') : 'skipped',
        ));

        return $result['status'] === 'down' ? 1 : 0;
    }

    /**
     * @return array{ok: bool, latency_ms: ?int}
     */
    private function web(): array
    {
        $url = rtrim((string) config('app.url'), '/') . '/health';
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"],
        ]);
        $started = hrtime(true);
        $body = @file_get_contents($url, false, $context);
        $elapsed = (int) round((hrtime(true) - $started) / 1_000_000);
        $statusLine = $http_response_header[0] ?? '';

        if ($body === false || preg_match('/\s(\d{3})\s?/', $statusLine, $match) !== 1) {
            return ['ok' => false, 'latency_ms' => null];
        }

        // 503 means the site answered but reported itself down.
        return ['ok' => (int) $match[1] === 200, 'latency_ms' => $elapsed];
    }
}
