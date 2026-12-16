<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Exceptions\NotFoundException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\MembershipRepository;
use App\Repositories\UserRepository;
use App\Services\Auth\SessionAuth;
use App\Services\Demo\DemoResetter;

final class DemoController
{
    private const ROLES = [
        'owner' => [
            'mailbox' => 'owner',
            'name' => 'Workspace owner',
            'person' => 'Peter Achieng',
            'blurb' => 'Full control: the queue, members and invitations, workspace settings and the audit log.',
        ],
        'admin' => [
            'mailbox' => 'nancy.wanjala',
            'name' => 'Administrator',
            'person' => 'Nancy Wanjala',
            'blurb' => 'Runs the operation: assigns work, manages teams, sites and categories.',
        ],
        'agent' => [
            'mailbox' => 'mercy.moraa',
            'name' => 'Agent',
            'person' => 'Mercy Moraa',
            'blurb' => 'Works the queue: replies to requesters, updates statuses, attaches files.',
        ],
    ];

    public function __construct(
        private readonly DemoResetter $demo,
        private readonly SessionAuth $auth,
        private readonly UserRepository $users,
        private readonly MembershipRepository $memberships,
    ) {
    }

    public function show(): Response
    {
        $this->ensureEnabled();

        $tenant = $this->demo->provision();

        if ($tenant !== null) {
            $this->demo->resetIfStale($tenant);
        }

        return view('demo.twig', [
            'roles' => self::ROLES,
            'tenant' => $tenant,
            'request_url' => $tenant === null
                ? null
                : route('public.request.show.identifier', ['identifier' => $tenant['slug']]),
            'errors' => session('errors') ?? [],
        ]);
    }

    public function start(Request $request): Response
    {
        $this->ensureEnabled();

        $role = self::ROLES[$request->string('role', '')] ?? null;

        if ($role === null) {
            return redirect(route('demo.show'))->withErrors(['role' => 'Choose a role to continue.']);
        }

        $tenant = $this->demo->provision();

        if ($tenant === null) {
            return redirect(route('demo.show'))
                ->withErrors(['role' => 'The demo workspace could not be prepared. Try again in a moment.']);
        }

        $this->demo->resetIfStale($tenant);

        $tenantId = (int) $tenant['id'];
        $user = $this->users->findByEmail($role['mailbox'] . '@' . $tenant['slug'] . '.example');

        if ($user === null || !$this->memberships->isActiveMember($tenantId, (int) $user['id'])) {
            return redirect(route('demo.show'))
                ->withErrors(['role' => 'That demo account is not available. Pick another role.']);
        }

        $this->auth->start((int) $user['id'], $tenantId, (int) $user['auth_version']);

        return redirect(route('app.home'))->with(
            'success',
            'Exploring the Demo Company workspace as ' . $role['person'] . ' — ' . strtolower($role['name']) . '. Demo data resets every 24 hours.',
        );
    }

    /**
     * The demo workspace is public and resets itself, so production keeps it
     * off unless DEMO_ENABLED=true.
     */
    private function ensureEnabled(): void
    {
        if (!config('app.demo_enabled', false)) {
            throw new NotFoundException();
        }
    }
}
