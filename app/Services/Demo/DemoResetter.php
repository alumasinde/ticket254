<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Database\Database;
use App\Repositories\TenantRepository;
use Throwable;

/**
 * Looks after the public demo workspace: provisions it on first use and
 * rebuilds its ticket data once it is more than a day old. Accounts,
 * memberships and sessions are never touched, so visitor logins survive
 * every reset.
 */
final class DemoResetter
{
    public const SLUG = 'glee-hotel-demo';

    private const MAX_AGE_SECONDS = 86400;

    public function __construct(
        private readonly Database $db,
        private readonly TenantRepository $tenants,
        private readonly GleeHotelDemoSeeder $seeder,
    ) {
    }

    /**
     * The demo tenant row, seeding it on first use. Null when the workspace
     * could not be created.
     */
    public function provision(): ?array
    {
        $tenant = $this->tenants->findBySlug(self::SLUG);

        if ($tenant !== null) {
            return $tenant;
        }

        try {
            $this->seeder->seed([
                'password' => 'Demo-' . bin2hex(random_bytes(12)) . '!',
            ]);
        } catch (Throwable) {
            return null;
        }

        $tenant = $this->tenants->findBySlug(self::SLUG);

        if ($tenant !== null) {
            $this->stamp((int) $tenant['id']);
        }

        return $tenant;
    }

    public function resetIfStale(array $tenant): bool
    {
        if (!$this->stale($tenant)) {
            return false;
        }

        $this->reset($tenant);

        return true;
    }

    /**
     * Rebuild the workspace's tickets, queue counters and notification
     * outbox, and clear uploaded attachment files. Tenants, users,
     * memberships, teams, sites and categories are preserved.
     */
    public function reset(array $tenant): void
    {
        $tenantId = (int) $tenant['id'];

        $this->db->transaction(function () use ($tenantId): void {
            $this->db->statement('DELETE FROM tickets WHERE tenant_id = ?', [$tenantId]);
            $this->db->statement('DELETE FROM ticket_counters WHERE tenant_id = ?', [$tenantId]);
            $this->db->statement('DELETE FROM notification_outbox WHERE tenant_id = ?', [$tenantId]);

            $this->seeder->reseedTickets($tenantId);

            $this->stamp($tenantId);
        });

        $this->purgeAttachments($tenantId);
    }

    private function stamp(int $tenantId): void
    {
        $this->db->statement(
            "UPDATE tenants SET settings_json = JSON_SET(COALESCE(settings_json, '{}'), '$.demo_reset_at', ?) WHERE id = ?",
            [time(), $tenantId],
        );
    }

    private function stale(array $tenant): bool
    {
        $settings = json_decode((string) ($tenant['settings_json'] ?? ''), true);
        $resetAt = is_array($settings) ? (int) ($settings['demo_reset_at'] ?? 0) : 0;

        return (time() - $resetAt) >= self::MAX_AGE_SECONDS;
    }

    private function purgeAttachments(int $tenantId): void
    {
        $dir = base_path('storage/private/' . $tenantId);

        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
