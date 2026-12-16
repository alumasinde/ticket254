<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Demo\KenyaDemoSeeder;
use RuntimeException;
use Tests\TestCase;

/**
 * The full seed (380 tickets) runs in the UI screenshot workflow, not here,
 * so the shared test database stays small. These tests cover the guards.
 */
final class KenyaDemoSeederTest extends TestCase
{
    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app->container()->get('config')->set('app.env', 'production');
        $seeder = $this->app->container()->get(KenyaDemoSeeder::class);

        try {
            $seeder->seed('a-long-demo-password');
            $this->fail('Seeding in production must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('production', $exception->getMessage());
        }

        $this->assertNull($this->db()->table('tenants')->where('slug', 'jamii-fresh')->first());
    }

    public function test_demo_uptime_history_is_only_added_to_an_empty_table(): void
    {
        $this->db()->statement('DELETE FROM uptime_checks');
        $seeder = $this->app->container()->get(KenyaDemoSeeder::class);
        $now = strtotime('2026-12-16 09:00:00 UTC');

        $rows = $seeder->seedUptime($now);

        $this->assertSame(90 * 48 + 1, $rows);
        $down = (int) $this->db()->selectOne("SELECT COUNT(*) AS n FROM uptime_checks WHERE status = 'down'")['n'];
        $this->assertSame(3, $down, 'One 90-minute outage at 30-minute checks.');

        $this->expectException(RuntimeException::class);
        $seeder->seedUptime($now);
    }

    protected function tearDown(): void
    {
        $this->db()->statement('DELETE FROM uptime_checks');

        parent::tearDown();
    }
}
