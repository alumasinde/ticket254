<?php

declare(strict_types=1);

namespace Tests\Feature\Status;

use App\Console\Commands\StatusCheckCommand;
use App\Http\Controllers\PublicSite\StatusController;
use App\Services\Status\UptimeHistory;
use Tests\TestCase;

final class StatusPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->db()->statement('DELETE FROM uptime_checks');
        $this->db()->statement('DELETE FROM notification_outbox');
    }

    public function test_health_reports_each_dependency_without_leaking_internals(): void
    {
        $response = $this->get('/health');
        $body = $this->jsonBody($response);

        $this->assertSame(200, $response->status());
        $this->assertSame('no-store', $response->headers()['Cache-Control'] ?? null);
        $this->assertSame('up', $body['status']);
        $this->assertTrue($body['checks']['database']['ok']);
        $this->assertIsInt($body['checks']['database']['latency_ms']);
        $this->assertArrayHasKey('free_percent', $body['checks']['disk']);
        $this->assertSame(0, $body['checks']['email_queue']['backlog']);

        $raw = $response->content();
        $this->assertStringNotContainsString(BASE_PATH, $raw);
        $this->assertStringNotContainsString('PHP', $raw);
        $this->assertStringNotContainsString((string) config('database.connections.mysql.database'), $raw);
    }

    public function test_late_or_failed_email_marks_the_service_degraded_not_down(): void
    {
        $this->db()->table('notification_outbox')->insert([
            'event_type' => 'ticket_reply',
            'recipient_email' => 'someone@example.com',
            'payload' => '{}',
            'status' => 'pending',
            'available_at' => gmdate('Y-m-d H:i:s', time() - 3600),
        ]);

        $body = $this->jsonBody($this->get('/health'));

        $this->assertSame('degraded', $body['status']);
        $this->assertFalse($body['checks']['email_queue']['ok']);
        $this->assertSame(1, $body['checks']['email_queue']['backlog']);
    }

    public function test_status_page_shows_components_and_waits_for_history(): void
    {
        $response = $this->get('/status');
        $page = $response->content();

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('All systems working', $page);
        $this->assertStringContainsString('Email notifications', $page);
        $this->assertStringContainsString('No checks have been recorded yet', $page);
        $this->assertStringNotContainsString(BASE_PATH, $page);
    }

    public function test_the_scheduled_check_records_history_shown_on_the_status_page(): void
    {
        /** @var StatusCheckCommand $command */
        $command = $this->app->container()->get(StatusCheckCommand::class);
        ob_start();
        $exit = $command->handle(['--no-web']);
        ob_end_clean();

        $this->assertSame(0, $exit);
        $row = $this->db()->selectOne('SELECT status, db_ok, web_ok FROM uptime_checks');
        $this->assertSame('up', $row['status']);
        $this->assertSame(1, (int) $row['db_ok']);
        $this->assertNull($row['web_ok']);

        $page = $this->get('/status')->content();
        $this->assertStringContainsString('uptime-bar-up', $page);
        $this->assertStringContainsString('100%', $page);
    }

    public function test_summary_counts_degraded_as_available_and_down_as_not(): void
    {
        $now = strtotime('2026-12-16 09:00:00 UTC');
        $rows = [
            ['2026-12-16 08:00:00', 'up'],
            ['2026-12-16 08:05:00', 'degraded'],
            ['2026-12-16 08:10:00', 'down'],
            ['2026-12-16 08:15:00', 'up'],
            ['2026-12-14 22:30:00', 'down'], // 01:30 on the 15th in Nairobi
            ['2026-08-01 10:00:00', 'down'], // outside 90 days
        ];
        foreach ($rows as [$at, $status]) {
            $this->db()->table('uptime_checks')->insert(['checked_at' => $at, 'status' => $status, 'db_ok' => 1]);
        }

        /** @var UptimeHistory $history */
        $history = $this->app->container()->get(UptimeHistory::class);
        $summary = $history->summary(90, 'Africa/Nairobi', $now);

        $this->assertCount(90, $summary['days']);
        $this->assertSame('2026-12-16', $summary['days'][89]['date']);
        $this->assertSame(75.0, (float) $summary['days'][89]['percent']);
        $this->assertSame(1, $summary['days'][88]['down'], 'Days follow Nairobi time.');
        $this->assertNull($summary['days'][0]['percent']);
        $this->assertSame(5, $summary['checks']);
        $this->assertSame(60.0, (float) $summary['percent']);
        $this->assertSame('2026-12-16 08:10:00', $summary['last_down']);
    }

    public function test_uptime_is_written_in_plain_words(): void
    {
        $this->assertSame('3 days, 4 hours', StatusController::duration(3 * 86400 + 4 * 3600 + 120));
        $this->assertSame('1 hour, 5 min', StatusController::duration(3900));
        $this->assertSame('7 min', StatusController::duration(420));
        $this->assertNull(StatusController::duration(null));
    }
}
