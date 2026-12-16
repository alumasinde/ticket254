<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Core\Request;
use App\Database\Database;
use App\Repositories\CategoryRepository;
use App\Repositories\MembershipRepository;
use App\Repositories\RoleRepository;
use App\Repositories\SiteRepository;
use App\Repositories\TeamRepository;
use App\Repositories\TenantRepository;
use App\Repositories\TicketRepository;
use App\Repositories\UserRepository;
use App\Services\Auth\RegisterWorkspace;
use App\Services\Tickets\CreateTicket;
use App\Services\Tickets\WorkTicket;
use App\Services\Tenants\TenantContext;
use App\Services\Workspace\InvitationService;
use App\Support\TicketReference;
use RuntimeException;

/**
 * Demo data only. Builds two Kenyan business workspaces with staff in every
 * role and a few hundred tickets spread over 90 days, every status, priority
 * and channel, so screens, reports and screenshots look like a workspace in
 * real use. Tickets go through the real services; afterwards their timestamps
 * are spread out so timelines, SLA and "updated ago" read naturally.
 *
 * The same random seed is used every run, so a fresh database always gets
 * the same people, subjects and mix. All addresses use the reserved
 * .example domain and queued emails are removed, so nothing reaches anyone.
 */
final class KenyaDemoSeeder
{
    private const DAY = 86400;

    public function __construct(
        private readonly Database $db,
        private readonly RegisterWorkspace $register,
        private readonly RoleRepository $roles,
        private readonly UserRepository $users,
        private readonly MembershipRepository $memberships,
        private readonly TeamRepository $teams,
        private readonly CategoryRepository $categories,
        private readonly SiteRepository $sites,
        private readonly TenantRepository $tenants,
        private readonly CreateTicket $create,
        private readonly TicketRepository $ticketRepo,
        private readonly WorkTicket $work,
        private readonly InvitationService $invitations,
    ) {
    }

    /**
     * @return list<array{name: string, slug: string, owner: string, tickets: int, staff: list<string>}>
     */
    public function seed(string $password, ?int $now = null): array
    {
        if (strtolower((string) config('app.env')) === 'production') {
            throw new RuntimeException('Demo data is never seeded when APP_ENV=production.');
        }

        if (mb_strlen($password) < 12) {
            throw new RuntimeException('The demo password must be at least 12 characters.');
        }

        $now ??= time();
        $results = [];

        foreach ($this->profiles() as $profile) {
            if ($this->tenants->findBySlug($profile['slug']) !== null) {
                throw new RuntimeException(
                    "Workspace [{$profile['slug']}] already exists. Seed into a fresh database.",
                );
            }
        }

        foreach ($this->profiles() as $profile) {
            mt_srand(crc32($profile['slug']));
            $results[] = $this->seedWorkspace($profile, $password, $now);
        }

        mt_srand();

        return $results;
    }

    /**
     * Demo only: 90 days of status checks every 30 minutes, with one outage
     * and a few slow periods, so /status has history to show. Refuses when
     * real checks are already recorded.
     */
    public function seedUptime(?int $now = null): int
    {
        if (strtolower((string) config('app.env')) === 'production') {
            throw new RuntimeException('Demo data is never seeded when APP_ENV=production.');
        }

        if ((int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM uptime_checks')['n'] ?? 0) > 0) {
            throw new RuntimeException('uptime_checks already has rows; demo history is only added to an empty table.');
        }

        $now ??= time();
        mt_srand(2026);
        $start = $now - 90 * self::DAY;
        $outage = $start + 41 * self::DAY + 2 * 3600;
        $rows = 0;

        for ($at = $start; $at <= $now; $at += 1800) {
            $status = 'up';

            if ($at >= $outage && $at < $outage + 5400) {
                $status = 'down';
            } elseif (mt_rand(1, 400) === 1) {
                $status = 'degraded';
            }

            $this->db->table('uptime_checks')->insert([
                'checked_at' => gmdate('Y-m-d H:i:s', $at),
                'status' => $status,
                'web_ok' => $status === 'down' ? 0 : 1,
                'web_ms' => $status === 'down' ? null : mt_rand(80, 260),
                'db_ok' => $status === 'down' ? 0 : 1,
                'db_ms' => $status === 'down' ? null : mt_rand(1, 6),
                'disk_free_pct' => 62.5,
                'email_backlog' => $status === 'degraded' ? mt_rand(1, 4) : 0,
            ]);
            $rows++;
        }

        mt_srand();

        return $rows;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array{name: string, slug: string, owner: string, tickets: int, staff: list<string>}
     */
    private function seedWorkspace(array $profile, string $password, int $now): array
    {
        $domain = $profile['slug'] . '.example';
        [$ownerFirst, $ownerLast] = $profile['owner'];
        $ownerEmail = strtolower($ownerFirst . '.' . $ownerLast) . '@' . $domain;

        $registered = $this->register->execute([
            'first_name' => $ownerFirst,
            'last_name' => $ownerLast,
            'email' => $ownerEmail,
            'password' => $password,
            'workspace_name' => $profile['name'],
            'slug' => $profile['slug'],
            'timezone' => 'Africa/Nairobi',
        ]);

        $tenantId = (int) $registered['tenant']['id'];
        $ownerId = (int) $registered['user']['id'];
        $ctx = new TenantContext(
            $tenantId,
            $ownerId,
            'owner',
            'Africa/Nairobi',
            $this->roles->permissionsForRole($this->roles->idByCode('owner')),
        );

        $teams = [];
        foreach ($this->teams->activeForTenant($tenantId) as $team) {
            $teams[(string) $team['name']] = (int) $team['id'];
        }

        $sites = [];
        foreach ($profile['sites'] as [$name, $address]) {
            $sites[] = $this->sites->create($ctx, ['name' => $name, 'address' => $address]);
        }

        $categories = [];
        foreach ($this->categories->activeForTenant($tenantId) as $category) {
            $categories[(string) $category['name']] = [
                'id' => (int) $category['id'],
                'team' => $category['team_id'] === null ? null : (int) $category['team_id'],
            ];
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $staff = [];
        $byTeam = [];
        $contexts = [];
        $emails = [$ownerEmail];
        $history = [];

        foreach ($profile['staff'] as [$role, $first, $last, $team, $status]) {
            $email = strtolower($first . '.' . $last) . '@' . $domain;
            $userId = $this->users->create([
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password_hash' => $hash,
            ]);
            $this->memberships->create($tenantId, $userId, $this->roles->idByCode($role));
            $this->teams->addMember($ctx, $teams[$team], $userId);
            $history[] = ['team.member_added', 'team', $teams[$team], ['user_id' => $userId]];
            $emails[] = $email . ($role !== 'agent' ? ' (' . $role . ')' : '') . ($status === 'disabled' ? ' (disabled)' : '');

            if ($status === 'disabled') {
                $this->memberships->updateStatus($tenantId, $userId, 'disabled');
                $history[] = ['member.disabled', 'member', $userId, []];
                continue;
            }

            $roleId = $this->roles->idByCode($role);
            $contexts[$userId] = new TenantContext(
                $tenantId,
                $userId,
                $role,
                'Africa/Nairobi',
                $this->roles->permissionsForRole($roleId),
            );
            $staff[] = $userId;
            $byTeam[$teams[$team]][] = $userId;
        }

        foreach ($profile['invites'] as [$email, $role]) {
            $this->invitations->invite(
                $ctx,
                ['email' => $email . '@' . $domain, 'role' => $role],
                Request::create('POST', '/demo/seed'),
            );
        }

        $tenant = $this->tenants->findById($tenantId);

        if ($tenant === null) {
            throw new RuntimeException('The demo workspace could not be reloaded.');
        }

        for ($i = 0; $i < $profile['tickets']; $i++) {
            $this->ticket($ctx, $tenant, $profile, $categories, $sites, $staff, $byTeam, $contexts, $now);
        }

        $this->seedAuditHistory($tenantId, $ownerId, $sites, $profile, $history, $now);

        // Nothing seeded here should ever be emailed.
        $this->db->statement('DELETE FROM notification_outbox WHERE tenant_id = ?', [$tenantId]);
        $this->db->statement(
            'UPDATE tenants SET created_at = ? WHERE id = ?',
            [gmdate('Y-m-d H:i:s', $now - 95 * self::DAY), $tenantId],
        );

        return [
            'name' => $profile['name'],
            'slug' => $profile['slug'],
            'owner' => $ownerEmail,
            'tickets' => $profile['tickets'],
            'staff' => $emails,
        ];
    }

    /**
     * @param array<string, mixed> $tenant
     * @param array<string, mixed> $profile
     * @param array<string, array{id: int, team: ?int}> $categories
     * @param list<int> $sites
     * @param list<int> $staff
     * @param array<int, list<int>> $byTeam
     * @param array<int, TenantContext> $contexts
     */
    private function ticket(
        TenantContext $ctx,
        array $tenant,
        array $profile,
        array $categories,
        array $sites,
        array $staff,
        array $byTeam,
        array $contexts,
        int $now,
    ): void {
        $categoryName = $this->weighted($profile['category_weights']);
        $category = $categories[$categoryName];
        [$subject, $description, $followUp, $reply] = $this->pick($profile['issues'][$categoryName]);
        $site = $this->pick($sites);
        $site = (int) $site;
        $siteName = $profile['sites'][array_search($site, $sites, true)][0];
        [$first, $last] = [$this->pick($this->firstNames()), $this->pick($this->lastNames())];
        $requester = $first . ' ' . $last;
        $replacements = ['{site}' => $siteName, '{first}' => $first];
        $subject = strtr($subject, $replacements);
        $description = strtr($description, $replacements);

        $ageDays = $this->age();
        $status = $this->statusFor($ageDays);
        $priority = $this->weighted(['low' => 20, 'normal' => 45, 'high' => 25, 'urgent' => 10]);
        $public = mt_rand(1, 100) <= 60;

        $input = [
            'requester_name' => $requester,
            'requester_email' => strtolower($first . '.' . $last . mt_rand(1, 99)) . '@customers.example',
            'requester_phone' => sprintf('+254 7%02d %03d %03d', mt_rand(0, 99), mt_rand(0, 999), mt_rand(0, 999)),
            'subject' => $subject,
            'description' => $description,
            'category_id' => $category['id'],
            'site_id' => $site,
        ];

        // Each step below is one moment in the ticket's life. After seeding,
        // every event and message is moved to its step's point in time.
        $steps = [];
        $mark = function (string $label) use ($ctx, &$steps, &$row): void {
            $steps[] = [
                'label' => $label,
                'event' => (int) ($this->db->selectOne(
                    'SELECT COALESCE(MAX(id), 0) AS id FROM ticket_events WHERE tenant_id = ? AND ticket_id = ?',
                    [$ctx->tenantId, (int) $row['id']],
                )['id'] ?? 0),
                'message' => (int) ($this->db->selectOne(
                    'SELECT COALESCE(MAX(id), 0) AS id FROM ticket_messages WHERE tenant_id = ? AND ticket_id = ?',
                    [$ctx->tenantId, (int) $row['id']],
                )['id'] ?? 0),
            ];
        };

        if ($public) {
            $created = $this->create->executePublic($tenant, $input);
        } else {
            $input['priority'] = $priority;
            $created = $this->create->execute($ctx, $input);
        }

        $reference = TicketReference::format((int) $created['number']);
        $row = $created['row'];
        $mark('created');

        if ($public && $priority !== (string) $row['priority_code']) {
            $row = $this->work->changePriority($ctx, $reference, [
                'priority' => $priority,
                'version' => (int) $row['version'],
            ])['row'];
            $mark('priority');
        }

        if (mt_rand(1, 100) <= 35) {
            $this->db->table('ticket_messages')->insert([
                'tenant_id' => $ctx->tenantId,
                'ticket_id' => (int) $row['id'],
                'author_name' => $requester,
                'visibility' => 'public',
                'source' => 'requester',
                'body' => $followUp,
            ]);
            $mark('requester');
        }

        if ($status !== 'open') {
            $pool = $byTeam[$category['team']] ?? $staff;
            $assignee = $this->pick($pool);
            $row = $this->work->assign($ctx, $reference, [
                'assigned_user_id' => $assignee,
                'version' => (int) $row['version'],
            ])['row'];
            $mark('assigned');

            // From here on the person who owns the ticket does the work, so
            // replies and notes carry their name, not the owner's.
            $ctx = $contexts[$assignee] ?? $ctx;
        }

        if (in_array($status, ['in_progress', 'pending', 'resolved', 'closed'], true)) {
            $row = $this->work->transition($ctx, $reference, [
                'status' => 'in_progress',
                'version' => (int) $row['version'],
            ])['row'];
            $mark('in_progress');

            $this->work->addMessage($ctx, $reference, ['visibility' => 'public', 'body' => $reply]);
            $row = $this->reload($ctx, $reference);
            $mark('first_response');

            if (mt_rand(1, 100) <= 40) {
                $this->work->addMessage($ctx, $reference, [
                    'visibility' => 'internal',
                    'body' => $this->pick($this->notes()),
                ]);
                $row = $this->reload($ctx, $reference);
                $mark('note');
            }
        }

        $next = match ($status) {
            'pending' => ['pending'],
            'resolved' => ['resolved'],
            'closed' => ['resolved', 'closed'],
            default => [],
        };

        foreach ($next as $code) {
            $row = $this->work->transition($ctx, $reference, [
                'status' => $code,
                'version' => (int) $row['version'],
            ])['row'];
            $mark($code);
        }

        $this->retime($ctx, (int) $row['id'], (string) $row['priority_code'], $steps, $ageDays, $status, $now);
    }

    /**
     * Spread the ticket's events and messages across its lifetime.
     *
     * @param list<array{label: string, event: int, message: int}> $steps
     */
    private function retime(
        TenantContext $ctx,
        int $ticketId,
        string $priority,
        array $steps,
        float $ageDays,
        string $status,
        int $now,
    ): void {
        $createdAt = $now - (int) ($ageDays * self::DAY);
        $finished = in_array($status, ['resolved', 'closed'], true);
        $maxSpan = max(600, $now - $createdAt - 300);
        $span = $finished
            ? min((int) ($maxSpan * mt_rand(40, 95) / 100), mt_rand(2, 96) * 3600)
            : (int) ($maxSpan * mt_rand(20, 95) / 100);
        $count = count($steps);
        $times = [];

        foreach ($steps as $index => $step) {
            $times[$index] = $count === 1
                ? $createdAt
                : $createdAt + (int) ($span * $index / ($count - 1));
        }

        $previousEvent = 0;
        $previousMessage = 0;
        $moments = [];

        foreach ($steps as $index => $step) {
            $at = gmdate('Y-m-d H:i:s', $times[$index]);
            $moments[$step['label']] = $at;

            $this->db->statement(
                'UPDATE ticket_events SET created_at = ?, updated_at = ? '
                . 'WHERE tenant_id = ? AND ticket_id = ? AND id > ? AND id <= ?',
                [$at, $at, $ctx->tenantId, $ticketId, $previousEvent, $step['event']],
            );
            $this->db->statement(
                'UPDATE ticket_messages SET created_at = ?, updated_at = ? '
                . 'WHERE tenant_id = ? AND ticket_id = ? AND id > ? AND id <= ?',
                [$at, $at, $ctx->tenantId, $ticketId, $previousMessage, $step['message']],
            );
            $previousEvent = max($previousEvent, $step['event']);
            $previousMessage = max($previousMessage, $step['message']);
        }

        $hours = ['low' => 72, 'normal' => 24, 'high' => 8, 'urgent' => 4][$priority] ?? 24;
        $last = gmdate('Y-m-d H:i:s', $times[$count - 1]);
        $due = $createdAt + $hours * 3600;

        // Most open work has had its due date agreed again with the requester;
        // about a third is left past its SLA so the overdue views have content.
        if (!$finished && $due < $now && mt_rand(1, 100) <= 65) {
            $due = $now + mt_rand(2, 72) * 3600;
        }

        $this->db->statement(
            'UPDATE tickets SET created_at = ?, updated_at = ?, due_at = ?, first_response_at = ?, '
            . 'resolved_at = ?, closed_at = ? WHERE tenant_id = ? AND id = ?',
            [
                gmdate('Y-m-d H:i:s', $createdAt),
                $last,
                gmdate('Y-m-d H:i:s', $due),
                $moments['first_response'] ?? null,
                $moments['resolved'] ?? null,
                $moments['closed'] ?? null,
                $ctx->tenantId,
                $ticketId,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Writes a believable admin history for the workspace's audit log, dated
     * across its first weeks. The seeder adds staff and sites directly, so
     * without this the log would show only the pending invitations.
     *
     * @param list<int> $sites
     * @param array<string, mixed> $profile
     * @param list<array{0: string, 1: string, 2: int, 3: array<string, mixed>}> $history
     */
    private function seedAuditHistory(int $tenantId, int $ownerId, array $sites, array $profile, array $history, int $now): void
    {
        $start = $now - 94 * self::DAY;
        $entries = [['settings.profile_updated', 'tenant', $tenantId, ['changed' => ['phone', 'address']], $start + 3600]];

        foreach ($sites as $i => $siteId) {
            $entries[] = ['site.created', 'site', $siteId, ['name' => $profile['sites'][$i][0]], $start + (2 + $i) * 3600];
        }

        foreach ($history as $i => [$action, $type, $id, $meta]) {
            $at = $action === 'member.disabled'
                ? $now - 20 * self::DAY + $i * 600
                : $start + self::DAY + $i * 5 * 3600;
            $entries[] = [$action, $type, $id, $meta, $at];
        }

        $entries[] = ['settings.public_form_updated', 'tenant', $tenantId, ['changed' => ['public_form_enabled', 'require_phone']], $start + 4 * self::DAY];

        foreach ($entries as [$action, $type, $id, $meta, $at]) {
            $this->db->table('audit_logs')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => $ownerId,
                'action' => $action,
                'resource_type' => $type,
                'resource_id' => (string) $id,
                'metadata' => $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR),
                'created_at' => gmdate('Y-m-d H:i:s', $at),
            ]);
        }

        // The pending invitations were sent "this week", not at seeding time.
        $this->db->statement(
            "UPDATE audit_logs SET created_at = ?, ip_address = NULL, user_agent = NULL
             WHERE tenant_id = ? AND action = 'invitation.sent'",
            [gmdate('Y-m-d H:i:s', $now - 2 * self::DAY), $tenantId],
        );
    }

    private function reload(TenantContext $ctx, string $reference): array
    {
        $found = $this->ticketRepo->findByNumber($ctx, (int) TicketReference::parse($reference));

        if ($found === null) {
            throw new RuntimeException('A demo ticket disappeared while seeding.');
        }

        return $found;
    }

    /** 45% from the last week, 30% from the last month, the rest up to 90 days. */
    private function age(): float
    {
        $roll = mt_rand(1, 100);

        if ($roll <= 45) {
            return mt_rand(1, 7 * 24 * 60) / (24 * 60);
        }

        if ($roll <= 75) {
            return mt_rand(8 * 24, 30 * 24) / 24;
        }

        return mt_rand(31 * 24, 90 * 24) / 24;
    }

    private function statusFor(float $ageDays): string
    {
        if ($ageDays <= 2) {
            return $this->weighted(['open' => 30, 'assigned' => 20, 'in_progress' => 30, 'pending' => 10, 'resolved' => 10]);
        }

        if ($ageDays <= 14) {
            return $this->weighted(['open' => 8, 'assigned' => 10, 'in_progress' => 22, 'pending' => 15, 'resolved' => 25, 'closed' => 20]);
        }

        return $this->weighted(['open' => 2, 'in_progress' => 4, 'pending' => 4, 'resolved' => 15, 'closed' => 75]);
    }

    /**
     * @param array<string, int> $weights
     */
    private function weighted(array $weights): string
    {
        $roll = mt_rand(1, array_sum($weights));

        foreach ($weights as $key => $weight) {
            $roll -= $weight;

            if ($roll <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_last($weights);
    }

    /**
     * @template T
     * @param list<T> $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    /**
     * @return list<string>
     */
    private function firstNames(): array
    {
        return ['Wanjiku', 'Otieno', 'Akinyi', 'Kiprono', 'Njeri', 'Mutua', 'Chebet', 'Omondi', 'Wambui',
            'Kamau', 'Atieno', 'Barasa', 'Nyambura', 'Kipchoge', 'Moraa', 'Mwende', 'Hassan', 'Amina',
            'Juma', 'Zawadi', 'Baraka', 'Imani', 'Fatuma', 'Ochieng', 'Wairimu', 'Kibet', 'Halima', 'Rehema'];
    }

    /**
     * @return list<string>
     */
    private function lastNames(): array
    {
        return ['Kamau', 'Odhiambo', 'Mwangi', 'Kiptoo', 'Wanjala', 'Mutiso', 'Owino', 'Njoroge', 'Ali',
            'Chege', 'Nyongesa', 'Rotich', 'Ndungu', 'Onyango', 'Mohamed', 'Wekesa', 'Kilonzo', 'Gitau'];
    }

    /**
     * @return list<string>
     */
    private function notes(): array
    {
        return [
            'Spare part is in the store; check the shelf label before ordering.',
            'Supplier promised delivery by Thursday. Follow up if it slips.',
            'Same fault as last month at this branch. Consider replacing the unit.',
            'Customer prefers a call after 2pm.',
            'Needs a manager sign-off before we spend on this.',
            'KPLC outage in the area this morning may be the cause.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function profiles(): array
    {
        return [
            [
                'name' => 'Jamii Fresh Supermarkets',
                'slug' => 'jamii-fresh',
                'owner' => ['Peter', 'Kamau'],
                'tickets' => 240,
                'sites' => [
                    ['Thika Road Branch', 'Thika Road Mall, Nairobi'],
                    ['Ngong Road Branch', 'Prestige Plaza, Ngong Road'],
                    ['Kisumu Branch', 'Oginga Odinga Street, Kisumu'],
                    ['Industrial Area Warehouse', 'Enterprise Road, Nairobi'],
                ],
                'staff' => [
                    ['admin', 'Grace', 'Wanjiru', 'IT', 'active'],
                    ['agent', 'Brian', 'Otieno', 'IT', 'active'],
                    ['agent', 'Faith', 'Chebet', 'IT', 'active'],
                    ['agent', 'Samuel', 'Mutua', 'Engineering', 'active'],
                    ['agent', 'Joyce', 'Akinyi', 'Engineering', 'active'],
                    ['agent', 'Kevin', 'Barasa', 'Housekeeping', 'active'],
                    ['agent', 'Lucy', 'Moraa', 'Front Office', 'active'],
                    ['agent', 'Dennis', 'Kiprop', 'IT', 'disabled'],
                ],
                'invites' => [['mercy.njeri', 'agent']],
                'category_weights' => [
                    'POS/Systems' => 30, 'Wi-Fi/Network' => 15, 'Computer/Printer' => 20,
                    'Room maintenance' => 15, 'Housekeeping' => 10, 'Other' => 10,
                ],
                'issues' => $this->retailIssues(),
            ],
            [
                'name' => 'Pwani Beach Resort',
                'slug' => 'pwani-beach',
                'owner' => ['Amina', 'Hassan'],
                'tickets' => 140,
                'sites' => [
                    ['Main Building', 'Diani Beach Road, Kwale'],
                    ['Garden Cottages', 'Diani Beach Road, Kwale'],
                    ['Mombasa Sales Office', 'Moi Avenue, Mombasa'],
                ],
                'staff' => [
                    ['admin', 'Juma', 'Mwinyi', 'Front Office', 'active'],
                    ['agent', 'Zawadi', 'Ali', 'Front Office', 'active'],
                    ['agent', 'Omar', 'Said', 'Engineering', 'active'],
                    ['agent', 'Halima', 'Mohamed', 'Housekeeping', 'active'],
                    ['agent', 'Baraka', 'Kahindi', 'IT', 'active'],
                ],
                'invites' => [['rehema.kazungu', 'agent']],
                'category_weights' => [
                    'Room maintenance' => 30, 'Housekeeping' => 25, 'Wi-Fi/Network' => 15,
                    'POS/Systems' => 10, 'Computer/Printer' => 5, 'Other' => 15,
                ],
                'issues' => $this->hotelIssues(),
            ],
        ];
    }

    /**
     * subject, description, requester follow-up, first staff reply.
     *
     * @return array<string, list<array{0: string, 1: string, 2: string, 3: string}>>
     */
    private function retailIssues(): array
    {
        return [
            'POS/Systems' => [
                ['Till 3 frozen at {site}', 'The till screen froze during the evening rush and customers are queueing at the other tills.', 'It froze again just now.', 'We are restarting the till remotely. Please use tills 1 and 2 meanwhile.'],
                ['M-Pesa payments not reflecting on the till', 'Customers pay by M-Pesa Till but the POS does not confirm, so cashiers ask them to pay twice.', 'Two customers have complained so far today.', 'We have checked the paybill callback and are reprocessing today\'s pending payments.'],
                ['Barcode scanner not reading at {site}', 'The scanner at the express till beeps but no item appears on the screen.', 'Cashiers are typing codes by hand.', 'A replacement scanner is on its way from the warehouse.'],
                ['Price on shelf does not match the till', 'Cooking oil 3L shows KSh 899 on the shelf but rings up at KSh 949.', 'Customers are asking for the shelf price.', 'Pricing has been corrected in the POS; please reprint the shelf labels.'],
            ],
            'Wi-Fi/Network' => [
                ['Internet down at {site}', 'No internet since morning, so card payments and stock sync are not working.', 'Still down after lunch.', 'Safaricom confirmed a fibre cut nearby; we have switched the branch to the 4G backup.'],
                ['Slow network at the back office', 'Stock reports take several minutes to load on the back office PCs.', 'It is slowest between 9 and 11am.', 'We are moving the CCTV recorder to its own network to free up bandwidth.'],
            ],
            'Computer/Printer' => [
                ['Receipt printer printing blank at {site}', 'The thermal printer feeds paper but nothing is printed.', 'The roll was changed and it is the same.', 'The print head needed cleaning; it is printing again.'],
                ['New laptop for {first} in accounts', 'Please set up a laptop with email and the accounting system for a new accounts assistant.', 'They start on Monday.', 'The laptop is imaged and ready for collection at head office.'],
                ['Label printer jammed in the bakery', 'The label printer for bread and cakes keeps jamming.', 'Please hurry, labels are needed for the morning bake.', 'We cleared the jam and replaced the worn roller.'],
            ],
            'Room maintenance' => [
                ['Cold room temperature rising at {site}', 'The dairy cold room is reading 9°C instead of 4°C.', 'Now 11°C, we are moving stock out.', 'A refrigeration technician is on the way; please keep the door closed.'],
                ['Roof leaking above aisle 5', 'Rain water drips onto the cereal shelves during heavy rain.', 'We have moved the stock but the floor is wet.', 'We have placed buckets and booked the roofer for tomorrow morning.'],
                ['Generator did not start during the power cut', 'Power went off for 40 minutes and the backup generator did not start.', 'The fridges warmed up during the outage.', 'The starter battery was flat; it has been replaced and tested.'],
            ],
            'Housekeeping' => [
                ['Washrooms need cleaning supplies at {site}', 'The customer washrooms are out of soap and tissue.', 'Customers have complained at the service desk.', 'Supplies have been delivered and the cleaning rota updated.'],
                ['Spillage in the beverage aisle', 'A pallet of soda broke and the floor is sticky.', 'It is still not cleaned.', 'The area is cordoned off and the cleaning team is on it.'],
            ],
            'Other' => [
                ['Delivery truck late to {site}', 'The morning delivery from the warehouse has not arrived and bread shelves are empty.', 'Still nothing at 11am.', 'The truck had a puncture on Mombasa Road and will arrive within the hour.'],
                ['Customer complaint about expired yoghurt', 'A customer bought yoghurt that expired two days ago and wants a refund.', 'They are waiting at the service desk.', 'Refund approved; the batch has been removed from all shelves.'],
                ['Request for extra security on payday weekend', 'Please arrange two extra guards for the end-of-month weekend.', 'Can you confirm by Thursday?', 'The security company has confirmed two extra guards for Friday to Sunday.'],
            ],
        ];
    }

    /**
     * @return array<string, list<array{0: string, 1: string, 2: string, 3: string}>>
     */
    private function hotelIssues(): array
    {
        return [
            'Room maintenance' => [
                ['AC not cooling in room 214', 'The guest says the AC runs but the room stays warm at night.', 'The guest has asked again this evening.', 'Engineering is regassing the unit; we offered the guest a fan meanwhile.'],
                ['Hot water not working in {site}', 'Guests in the cottages report cold water in the showers this morning.', 'Three rooms are affected now.', 'The solar heater valve was stuck; hot water is back.'],
                ['Broken balcony door lock', 'The sliding door in room 108 does not lock.', 'The guest is worried about security.', 'The lock has been replaced and tested with the guest.'],
                ['Pool pump making loud noise', 'The pool pump is very noisy and guests at the pool bar complained.', 'Still noisy.', 'The pump bearing is worn; a new one arrives from Mombasa tomorrow.'],
            ],
            'Housekeeping' => [
                ['Late room service cleaning in {site}', 'Rooms were not cleaned until after 3pm and guests waited.', 'Guests in room 12 are asking again.', 'We added a second cleaner to the cottages for the busy season.'],
                ['Extra towels and mosquito nets for room 305', 'A family of four needs extra towels and two more mosquito nets.', 'They are back from the beach and waiting.', 'Delivered to the room at 5:10pm.'],
                ['Laundry returned with stains', 'A guest says two shirts came back from laundry with stains.', 'The guest wants compensation.', 'The manager has apologised and the laundry charge is waived.'],
            ],
            'Wi-Fi/Network' => [
                ['Guest Wi-Fi weak at the beach bar', 'Guests at the beach bar cannot connect to the Wi-Fi.', 'A conference group needs it this afternoon.', 'We are installing an outdoor access point near the bar.'],
                ['Wi-Fi voucher printer not working at reception', 'Reception cannot print Wi-Fi vouchers for new guests.', 'Still failing.', 'The voucher printer was reconnected to the network.'],
            ],
            'POS/Systems' => [
                ['Restaurant POS not sending orders to the kitchen', 'Orders from the restaurant POS are not printing in the kitchen.', 'Waiters are writing orders by hand.', 'The kitchen printer IP changed; the POS has been updated.'],
                ['Card machine declining all cards', 'The card terminal at reception declines every card.', 'Guests are checking out now.', 'The bank pushed an update; the terminal has been restarted and works.'],
            ],
            'Computer/Printer' => [
                ['Reservations PC very slow', 'The reservations computer takes minutes to open bookings.', 'It is slowing check-in.', 'We cleaned up the disk and added memory.'],
            ],
            'Other' => [
                ['Airport transfer did not show up', 'A guest arriving at Moi International Airport waited an hour for the transfer.', 'The guest is now taking a taxi.', 'We have refunded the transfer and spoken to the driver company.'],
                ['Monkeys getting into the cottages', 'Vervet monkeys entered two cottages through open windows.', 'They took fruit from room 7.', 'Housekeeping now closes windows during cleaning and we added notices in rooms.'],
                ['Booking request for a wedding in August', 'A client wants to book the garden for a wedding of 150 guests.', 'They want a quote this week.', 'Sales will send a quote by Friday.'],
            ],
        ];
    }
}
