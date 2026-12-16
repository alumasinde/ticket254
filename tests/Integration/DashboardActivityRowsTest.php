<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\DashboardRepository;
use App\Services\Tenants\TenantContext;
use Tests\Support\BuildsTickets;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class DashboardActivityRowsTest extends TestCase
{
    use BuildsTickets;
    use BuildsWorkspaces;

    public function test_each_ticket_appears_once_whether_created_resolved_or_both_in_the_window(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $this->createTicketViaApi(['subject' => 'Created and resolved this week']);
        $this->createTicketViaApi(['subject' => 'Created long ago, resolved this week']);
        $this->createTicketViaApi(['subject' => 'Created this week, still open']);
        $this->createTicketViaApi(['subject' => 'Outside the window']);

        $now = gmdate('Y-m-d H:i:s');
        $old = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
        $set = fn (int $n, string $created, ?string $resolved) => $this->db()->statement(
            'UPDATE tickets SET created_at = ?, resolved_at = ? WHERE tenant_id = ? AND ticket_number = ?',
            [$created, $resolved, $fixture['tenant_id'], $n],
        );
        $set(1, $now, $now);
        $set(2, $old, $now);
        $set(3, $now, null);
        $set(4, $old, $old);

        $ctx = new TenantContext($fixture['tenant_id'], $fixture['user_id'], 'owner', 'Africa/Nairobi', ['tickets.view_all']);
        $rows = $this->app->container()->get(DashboardRepository::class)
            ->activityRows($ctx, gmdate('Y-m-d H:i:s', time() - 7 * 86400), gmdate('Y-m-d H:i:s', time() + 60));

        $this->assertCount(3, $rows);
    }
}
