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
use App\Repositories\TicketEventRepository;
use App\Repositories\TicketMessageRepository;
use App\Repositories\TicketRepository;
use App\Repositories\UserRepository;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\RegisterWorkspace;
use App\Services\Tickets\CreateTicket;
use App\Services\Tickets\WorkTicket;
use App\Services\Tenants\TenantContext;
use App\Support\PublicUrl;
use App\Support\Slug;
use App\Support\TicketReference;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Builds one complete Glee Hotel workspace for a pilot demo. Every ticket goes
 * through the real services so timelines, counters and the outbox behave as
 * they would in production.
 */
final class GleeHotelDemoSeeder
{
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
        private readonly CreateTicket $tickets,
        private readonly TicketRepository $ticketRepo,
        private readonly WorkTicket $work,
        private readonly TicketMessageRepository $messages,
        private readonly TicketEventRepository $events,
        private readonly AuditLogger $audit,
        private readonly PublicUrl $urls,
    ) {
    }

    /**
     * @param array{email?: string, password?: string, slug?: string} $options
     * @return array<string, mixed>
     */
    public function seed(array $options = []): array
    {
        $slug = trim((string) ($options['slug'] ?? 'demo-company'));
        $email = strtolower(trim((string) ($options['email'] ?? ('owner@' . $slug . '.example'))));
        $password = (string) ($options['password'] ?? '');
        $generated = false;

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Enter a valid owner email address.');
        }

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1
            || mb_strlen($slug) < 3
            || mb_strlen($slug) > 40
            || Slug::isReserved($slug)
        ) {
            throw new RuntimeException('The demo slug must be 3-40 lowercase letters, numbers or single hyphens.');
        }

        if ($password === '') {
            $password = 'Demo-' . bin2hex(random_bytes(6)) . '!';
            $generated = true;
        }

        if (mb_strlen($password) < 12) {
            throw new RuntimeException('The demo password must be at least 12 characters.');
        }

        if ($this->tenants->findBySlug($slug) !== null) {
            throw new RuntimeException("Workspace [$slug] already exists. Choose another --slug.");
        }

        if ($this->users->findByEmail($email) !== null) {
            throw new RuntimeException("A user with [$email] already exists. Choose another --email.");
        }

        return $this->db->transaction(function () use ($email, $slug, $password, $generated): array {
            $registered = $this->register->execute([
                'first_name' => 'Peter',
                'last_name' => 'Achieng',
                'email' => $email,
                'password' => $password,
                'workspace_name' => 'Demo Company',
                'slug' => $slug,
                'timezone' => 'Africa/Nairobi',
            ]);

            $tenantId = (int) $registered['tenant']['id'];
            $ownerId = (int) $registered['user']['id'];
            $timezone = (string) $registered['tenant']['timezone'];
            $ownerRoleId = $this->roles->idByCode('owner');
            $ctx = new TenantContext($tenantId, $ownerId, 'owner', $timezone, $this->roles->permissionsForRole($ownerRoleId));

            $teams = [];
            foreach ($this->teams->activeForTenant($tenantId) as $team) {
                $teams[(string) $team['name']] = (int) $team['id'];
            }

            $sites = [];
            foreach ([
                ['Head Office', 'Kenyatta Avenue, Nairobi'],
                ['Westlands Branch', 'Ring Road, Westlands'],
                ['Depot', 'Airport North Road, Embakasi'],
            ] as [$name, $address]) {
                $sites[$name] = $this->sites->create($ctx, ['name' => $name, 'address' => $address]);
            }

            $staff = $this->staff($ctx, $tenantId, $password, $teams, $slug);

            $categories = [];
            foreach ($this->categories->activeForTenant($tenantId) as $category) {
                $categories[(string) $category['name']] = (int) $category['id'];
            }

            $ticketCount = $this->tickets($ctx, $timezone, $categories, $sites, $staff);

            $tenant = $this->tenants->findById($tenantId);

            if ($tenant === null) {
                throw new RuntimeException('The demo workspace could not be reloaded.');
            }

            $this->audit->record(
                Request::create('POST', '/demo/seed'),
                $tenantId,
                $ownerId,
                'demo.seeded',
                'tenant',
                $tenantId,
                [
                    'sites' => count($sites),
                    'members' => count($staff) + 1,
                    'tickets' => $ticketCount,
                ],
            );

            return [
                'tenant_id' => $tenantId,
                'slug' => $slug,
                'owner_email' => $email,
                'password' => $password,
                'generated_password' => $generated,
                'staff' => array_map(static fn (array $member): string => $member['email'], $staff),
                'sites' => count($sites),
                'members' => count($staff) + 1,
                'tickets' => $ticketCount,
                'public_url' => $this->urls->requestForm($tenant),
            ];
        });
    }

    /**
     * Rebuild the ticket load in an already-seeded demo workspace. Accounts,
     * teams, sites and categories stay exactly as visitors left them — only
     * the tickets are recreated.
     */
    public function reseedTickets(int $tenantId): int
    {
        $tenant = $this->tenants->findById($tenantId);

        if ($tenant === null) {
            throw new RuntimeException('The demo workspace no longer exists.');
        }

        $ownerRoleId = $this->roles->idByCode('owner');
        $ownerId = null;
        $staff = [];

        foreach ($this->memberships->listForTenant($tenantId) as $member) {
            if ((string) $member['membership_status'] !== 'active') {
                continue;
            }

            $first = (string) $member['first_name'];
            $staff[$first] = [
                'id' => (int) $member['id'],
                'email' => (string) $member['email'],
                'name' => $first . ' ' . (string) $member['last_name'],
            ];

            if ($ownerId === null && (string) $member['role_code'] === 'owner') {
                $ownerId = (int) $member['id'];
            }
        }

        if ($ownerId === null) {
            throw new RuntimeException('The demo workspace has no active owner.');
        }

        $timezone = (string) $tenant['timezone'];
        $ctx = new TenantContext(
            $tenantId,
            $ownerId,
            'owner',
            $timezone,
            $this->roles->permissionsForRole($ownerRoleId),
        );

        $categories = [];
        foreach ($this->categories->activeForTenant($tenantId) as $category) {
            $categories[(string) $category['name']] = (int) $category['id'];
        }

        $sites = [];
        foreach ($this->sites->activeForTenant($tenantId) as $site) {
            $sites[(string) $site['name']] = (int) $site['id'];
        }

        return $this->tickets($ctx, $timezone, $categories, $sites, $staff);
    }

    /**
     * @param array<string, int> $teams
     * @return array<string, array{id: int, email: string, name: string}>
     */
    private function staff(TenantContext $ctx, int $tenantId, string $password, array $teams, string $slug): array
    {
        $definitions = [
            ['admin', 'Nancy', 'Wanjala', 'nancy.wanjala', 'IT'],
            ['agent', 'Winnie', 'Mwangi', 'winnie.mwangi', 'IT'],
            ['agent', 'Dennis', 'Otieno', 'dennis.otieno', 'IT'],
            ['agent', 'Faith', 'Kamau', 'faith.kamau', 'IT'],
            ['agent', 'George', 'Wafula', 'george.wafula', 'Engineering'],
            ['agent', 'Lucy', 'Njeri', 'lucy.njeri', 'Engineering'],
            ['agent', 'Moses', 'Kiprop', 'moses.kiprop', 'Engineering'],
            ['agent', 'Susan', 'Atieno', 'susan.atieno', 'Housekeeping'],
            ['agent', 'Kevin', 'Barasa', 'kevin.barasa', 'Housekeeping'],
            ['agent', 'Esther', 'Chebet', 'esther.chebet', 'Housekeeping'],
            ['agent', 'Jane', 'Nyambura', 'jane.nyambura', 'Front Office'],
            ['agent', 'Paul', 'Kariuki', 'paul.kariuki', 'Front Office'],
            ['agent', 'Mercy', 'Moraa', 'mercy.moraa', 'Front Office'],
        ];

        $staff = [];
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $domain = $slug . '.example';

        foreach ($definitions as [$role, $first, $last, $mailbox, $team]) {
            $email = $mailbox . '@' . $domain;
            $userId = $this->users->create([
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password_hash' => $hash,
            ]);

            $this->memberships->create($tenantId, $userId, $this->roles->idByCode($role));
            $this->teams->addMember($ctx, $teams[$team], $userId);

            $staff[$first] = [
                'id' => $userId,
                'email' => $email,
                'name' => $first . ' ' . $last,
            ];
        }

        return $staff;
    }

    /**
     * @param array<string, int> $categories
     * @param array<string, int> $sites
     * @param array<string, array{id: int, email: string, name: string}> $staff
     */
    private function tickets(TenantContext $ctx, string $timezone, array $categories, array $sites, array $staff): int
    {
        $specs = $this->specs();

        foreach ($specs as $index => $spec) {
            $input = [
                'requester_name' => $spec['requester'],
                'requester_email' => $spec['email'],
                'requester_phone' => $spec['phone'],
                'subject' => $spec['subject'],
                'description' => $spec['description'],
                'category_id' => $categories[$spec['category']] ?? null,
                'site_id' => $sites[$spec['site']] ?? null,
                'priority' => $spec['priority'],
            ];

            if ($spec['overdue_days'] !== null) {
                $input['due_at'] = (new DateTimeImmutable(
                    $spec['overdue_days'] . ' days ago',
                    new DateTimeZone($timezone),
                ))->format('Y-m-d H:i');
            }

            $created = $this->tickets->execute($ctx, $input);
            $reference = TicketReference::format((int) $created['number']);
            $row = $created['row'];
            $assigneeId = $spec['assignee'] === null ? null : ($staff[$spec['assignee']]['id'] ?? null);

            if ($assigneeId !== null) {
                $detail = $this->work->assign($ctx, $reference, [
                    'assigned_user_id' => $assigneeId,
                    'version' => (int) $row['version'],
                ]);
                $row = $detail['row'];
            }

            if ($spec['requester_message'] !== null) {
                $this->messages->createRequester(
                    $ctx->tenantId,
                    (int) $row['id'],
                    (string) $row['requester_name'],
                    $spec['requester_message'],
                );
                $this->events->record($ctx->tenantId, (int) $row['id'], null, 'requester_replied');
            }

            if ($spec['reply'] !== null) {
                $this->work->addMessage($ctx, $reference, [
                    'visibility' => 'public',
                    'body' => $spec['reply'],
                ]);
                $row = $this->reload($ctx, $reference);
            }

            if ($spec['note'] !== null) {
                $this->work->addMessage($ctx, $reference, [
                    'visibility' => 'internal',
                    'body' => $spec['note'],
                ]);
                $row = $this->reload($ctx, $reference);
            }

            foreach ($spec['statuses'] as $status) {
                if ((string) $row['status_code'] === $status) {
                    continue;
                }

                $detail = $this->work->transition($ctx, $reference, [
                    'status' => $status,
                    'version' => (int) $row['version'],
                ]);
                $row = $detail['row'];
            }

            // Backdate creation so the dashboard shows plausible resolution times
            // rather than 0h for a workspace seeded seconds ago.
            $ageMinutes = 30 + ($index * 13);
            $this->db->statement(
                'UPDATE tickets SET created_at = DATE_SUB(created_at, INTERVAL ' . $ageMinutes . ' MINUTE) '
                . 'WHERE tenant_id = ? AND id = ?',
                [$ctx->tenantId, (int) $row['id']],
            );
        }

        return count($specs);
    }

    /**
     * @return array<string, mixed>
     */
    private function reload(TenantContext $ctx, string $reference): array
    {
        $found = $this->ticketRepo->findByNumber($ctx, (int) TicketReference::parse($reference));

        if ($found === null) {
            throw new RuntimeException('A demo ticket disappeared while seeding.');
        }

        return $found;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function specs(): array
    {
        return [
            [
                'requester' => 'Grace Wambui', 'email' => 'grace.wambui@example.co.ke', 'phone' => '+254 712 100 101',
                'subject' => 'Air conditioning not cooling in the boardroom',
                'description' => 'The AC in the main boardroom runs but the room stays warm; a client workshop is booked there this week.',
                'category' => 'Room maintenance', 'site' => 'Westlands Branch', 'priority' => 'urgent',
                'assignee' => 'Moses', 'overdue_days' => 2, 'statuses' => ['in_progress'],
                'requester_message' => 'It is very hot in the afternoon. Please check before the 2pm session.',
                'reply' => 'Our technician is on site and will check the compressor before 2pm. We will update you here.',
                'note' => null,
            ],
            [
                'requester' => 'James Mwangi', 'email' => 'james.mwangi@example.co.ke', 'phone' => '+254 722 100 102',
                'subject' => 'Wi-Fi keeps dropping on the second floor',
                'description' => 'Connection drops every few minutes on both phones and laptops across the second floor.',
                'category' => 'Wi-Fi/Network', 'site' => 'Head Office', 'priority' => 'high',
                'assignee' => 'Winnie', 'overdue_days' => null, 'statuses' => ['in_progress'],
                'requester_message' => 'It happens mostly in the afternoon, around 3pm.',
                'reply' => 'We are checking the corridor access point and will confirm once the channel is changed.',
                'note' => null,
            ],
            [
                'requester' => 'Reception', 'email' => 'reception@example.co.ke', 'phone' => '+254 733 100 103',
                'subject' => 'Receipt printer at the till will not print',
                'description' => 'Till 1 prints blank receipts. Card payments still go through.',
                'category' => 'POS/Systems', 'site' => 'Head Office', 'priority' => 'urgent',
                'assignee' => 'Dennis', 'overdue_days' => 1, 'statuses' => ['in_progress'],
                'requester_message' => null,
                'reply' => 'We have swapped the paper roll and are testing the printer driver now.',
                'note' => 'Spare thermal printer is in the IT store if the driver rollback fails.',
            ],
            [
                'requester' => 'Achieng Odhiambo', 'email' => 'achieng.odhiambo@example.co.ke', 'phone' => '+254 711 100 104',
                'subject' => 'Leaking tap in the ground-floor washroom',
                'description' => 'Water pools under the sink after each use and the floor stays wet.',
                'category' => 'Room maintenance', 'site' => 'Westlands Branch', 'priority' => 'high',
                'assignee' => 'Lucy', 'overdue_days' => null, 'statuses' => ['in_progress'],
                'requester_message' => null,
                'reply' => 'A wet-floor sign is in place and maintenance is replacing the tap seal today.',
                'note' => null,
            ],
            [
                'requester' => 'Mary Njoki', 'email' => 'mary.njoki@example.co.ke', 'phone' => '+254 720 100 105',
                'subject' => 'Stationery and kitchen supplies for the third floor',
                'description' => 'Please restock A4 paper, pens and the kitchen basics for the third-floor team.',
                'category' => 'Housekeeping', 'site' => 'Head Office', 'priority' => 'low',
                'assignee' => 'Susan', 'overdue_days' => null, 'statuses' => ['in_progress', 'resolved'],
                'requester_message' => 'Please send them before end of day.',
                'reply' => 'Delivered to the third floor at 3:40pm.',
                'note' => null,
            ],
            [
                'requester' => 'David Kariuki', 'email' => 'david.kariuki@example.co.ke', 'phone' => '+254 701 100 106',
                'subject' => 'Meeting room display will not turn on',
                'description' => 'The display in meeting room 2 stays dark even after a power reset and cable check.',
                'category' => 'Room maintenance', 'site' => 'Head Office', 'priority' => 'normal',
                'assignee' => 'George', 'overdue_days' => null, 'statuses' => ['pending'],
                'requester_message' => null,
                'reply' => 'We have ordered a replacement display cable and will install it tomorrow morning.',
                'note' => 'Awaiting delivery from the supplier; ETA 10am.',
            ],
            [
                'requester' => 'Reception', 'email' => 'reception@example.co.ke', 'phone' => '+254 734 100 107',
                'subject' => 'Access card reader rejects new staff cards',
                'description' => 'Three cards issued this morning fail at the main entrance reader.',
                'category' => 'POS/Systems', 'site' => 'Head Office', 'priority' => 'high',
                'assignee' => 'Faith', 'overdue_days' => null, 'statuses' => ['in_progress', 'resolved'],
                'requester_message' => 'Staff are waiting at the door, please treat as urgent.',
                'reply' => 'The reader was re-synced and all three cards are working. Please retest with the next new starter.',
                'note' => null,
            ],
            [
                'requester' => 'Facilities Supervisor', 'email' => 'facilities@example.co.ke', 'phone' => '+254 735 100 108',
                'subject' => 'Courier pickup missed this morning',
                'description' => 'The 7am courier pickup did not arrive; two parcels are staged at reception.',
                'category' => 'Housekeeping', 'site' => 'Westlands Branch', 'priority' => 'low',
                'assignee' => 'Kevin', 'overdue_days' => null, 'statuses' => ['in_progress', 'resolved', 'closed'],
                'requester_message' => null,
                'reply' => 'The courier collected both parcels at midday and delivery is scheduled for 4pm.',
                'note' => null,
            ],
            [
                'requester' => 'Events Team', 'email' => 'events@example.co.ke', 'phone' => '+254 736 100 109',
                'subject' => 'Projector flickers during presentations',
                'description' => 'The boardroom projector dims and flickers every few minutes over HDMI.',
                'category' => 'Computer/Printer', 'site' => 'Head Office', 'priority' => 'normal',
                'assignee' => null, 'overdue_days' => null, 'statuses' => [],
                'requester_message' => null,
                'reply' => null,
                'note' => 'Vendor booked for Thursday morning; keep the room free until 11am.',
            ],
            [
                'requester' => 'Catering Manager', 'email' => 'catering@example.co.ke', 'phone' => '+254 737 100 110',
                'subject' => 'Kitchen supplies ran out during the lunch rush',
                'description' => 'The staff kitchen ran out of supplies at lunch and restock took over 20 minutes.',
                'category' => 'Other', 'site' => 'Head Office', 'priority' => 'low',
                'assignee' => 'Mercy', 'overdue_days' => null, 'statuses' => ['in_progress'],
                'requester_message' => null,
                'reply' => 'We have added a midday restock run at 11:30 and will monitor the next two weeks.',
                'note' => null,
            ],
            [
                'requester' => 'Night Shift', 'email' => 'nightshift@example.co.ke', 'phone' => '+254 738 100 111',
                'subject' => 'Noise complaint near the loading bay',
                'description' => 'Staff report drilling noise from contractor work at the loading bay after 8pm.',
                'category' => 'Other', 'site' => 'Westlands Branch', 'priority' => 'normal',
                'assignee' => 'Paul', 'overdue_days' => null, 'statuses' => ['pending'],
                'requester_message' => null,
                'reply' => 'Security spoke to the contractor crew and work stopped at 8:35pm.',
                'note' => 'Follow up at the morning handover with night security.',
            ],
            [
                'requester' => 'Accounts', 'email' => 'accounts@example.co.ke', 'phone' => '+254 739 100 112',
                'subject' => 'Invoice discrepancy on account 88214',
                'description' => 'The invoice shows a duplicate service charge but the client only approved one.',
                'category' => 'Other', 'site' => 'Head Office', 'priority' => 'high',
                'assignee' => 'Jane', 'overdue_days' => null, 'statuses' => ['in_progress', 'resolved', 'closed'],
                'requester_message' => null,
                'reply' => 'The duplicate charge has been reversed and a corrected invoice emailed to the client.',
                'note' => null,
            ],
            [
                'requester' => 'Maintenance Lead', 'email' => 'maintenance@example.co.ke', 'phone' => '+254 740 100 113',
                'subject' => 'Generator service overdue',
                'description' => 'The backup generator has run 520 hours since the last service; the manual says 500.',
                'category' => 'Room maintenance', 'site' => 'Depot', 'priority' => 'high',
                'assignee' => 'Moses', 'overdue_days' => 3, 'statuses' => ['in_progress'],
                'requester_message' => 'Can we schedule this before the rainy season power cuts?',
                'reply' => 'The service is booked for Friday morning and the generator stays on bypass until then.',
                'note' => null,
            ],
            [
                'requester' => 'HR Office', 'email' => 'hr@example.co.ke', 'phone' => '+254 741 100 114',
                'subject' => 'Email account for the new Depot supervisor',
                'description' => 'Please create an email account for the new depot supervisor starting Monday.',
                'category' => 'Computer/Printer', 'site' => 'Depot', 'priority' => 'normal',
                'assignee' => null, 'overdue_days' => null, 'statuses' => [],
                'requester_message' => null,
                'reply' => null,
                'note' => null,
            ],
        ];
    }
}
