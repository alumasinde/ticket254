<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Repositories\MembershipRepository;
use App\Repositories\UserRepository;

final class LoginUser
{
    /**
     * Verified when the email is unknown, so a miss costs the same time as a wrong
     * password and response timing does not reveal which emails have accounts.
     */
    private const TIMING_HASH = '$2y$10$aaHGfBjhloduWa1R26yLy.YTRBEXLGB5g7FUNSHE.UicxpNzQVu5y';

    public function __construct(
        private readonly UserRepository $users,
        private readonly MembershipRepository $memberships,
        private readonly SessionAuth $auth,
    ) {
    }

    /**
     * @return array{
     *     user: array<string, mixed>,
     *     workspaces: list<array{id: int, name: string, slug: string, role: string}>,
     *     active_workspace_id: ?int
     * }|null
     */
    public function attempt(string $email, string $password): ?array
    {
        $user = $this->users->findByEmail($email);

        if ($user === null) {
            password_verify($password, self::TIMING_HASH);

            return null;
        }

        if ((string) $user['status'] !== 'active'
            || !password_verify($password, (string) $user['password_hash'])
        ) {
            return null;
        }

        $userId = (int) $user['id'];
        $workspaces = $this->memberships->activeWorkspacesForUser($userId);
        $activeWorkspaceId = $workspaces[0]['id'] ?? null;

        $this->auth->start($userId, $activeWorkspaceId, (int) $user['auth_version']);
        $this->users->recordLogin($userId);

        return [
            'user' => $user,
            'workspaces' => $workspaces,
            'active_workspace_id' => $activeWorkspaceId,
        ];
    }
}
