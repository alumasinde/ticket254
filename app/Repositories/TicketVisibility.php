<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Services\Tenants\TenantContext;

/**
 * The one SQL rule for which tickets a staff member may see: everything in
 * the workspace with tickets.view_all, otherwise tickets assigned to them or
 * routed to one of their teams. TicketAccess::canView applies the same rule
 * to a single loaded row; keep the two in step.
 */
final class TicketVisibility
{
    /**
     * @return array{0: list<string>, 1: list<mixed>} conditions and their bindings
     */
    public static function conditions(TenantContext $ctx, string $alias = 't'): array
    {
        $conditions = [$alias . '.tenant_id = ?'];
        $bindings = [$ctx->tenantId];

        if (!$ctx->can('tickets.view_all')) {
            $conditions[] = '(' . $alias . '.assigned_user_id = ? OR ' . $alias . '.team_id IN ('
                . 'SELECT vtm.team_id FROM team_members vtm WHERE vtm.tenant_id = ? AND vtm.user_id = ?))';
            array_push($bindings, $ctx->userId, $ctx->tenantId, $ctx->userId);
        }

        return [$conditions, $bindings];
    }
}
