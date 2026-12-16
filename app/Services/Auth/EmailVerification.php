<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Database\Database;
use App\Repositories\NotificationOutboxRepository;

/**
 * Confirms that the person who signed up owns the email address they gave.
 *
 * A workspace made through public sign-up starts with
 * tenants.awaiting_verification = 1. Until the owner opens the emailed link,
 * the outbox holds the workspace's emails and invitations are refused, so a
 * throwaway sign-up cannot be used to send mail to strangers.
 *
 * Only the SHA-256 of a token is stored. A token works once and expires
 * after security.signup.verification_hours (EMAIL_VERIFY_HOURS).
 */
final class EmailVerification
{
    public const EVENT = 'email_verification';

    public function __construct(
        private readonly Database $db,
        private readonly NotificationOutboxRepository $outbox,
    ) {
    }

    /**
     * Marks the workspace as waiting, retires older links and emails a new one.
     */
    public function issue(int $userId, int $tenantId): void
    {
        $this->db->transaction(function () use ($userId, $tenantId): void {
            $user = $this->db->table('users')->where('id', $userId)->first();
            $tenant = $this->db->table('tenants')->where('id', $tenantId)->first();

            if ($user === null || $tenant === null) {
                return;
            }

            $this->db->table('tenants')->where('id', $tenantId)->update(['awaiting_verification' => 1]);

            $this->db->statement(
                'UPDATE email_verifications SET used_at = UTC_TIMESTAMP() '
                . 'WHERE user_id = ? AND tenant_id = ? AND used_at IS NULL',
                [$userId, $tenantId],
            );

            $token = bin2hex(random_bytes(32));
            $hours = $this->hours();
            $email = (string) $user['email'];

            $this->db->table('email_verifications')->insert([
                'user_id' => $userId,
                'tenant_id' => $tenantId,
                'email' => $email,
                'token_hash' => hash('sha256', $token),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + $hours * 3600),
            ]);

            $this->outbox->enqueue(
                $tenantId,
                null,
                self::EVENT,
                $email,
                trim((string) $user['first_name'] . ' ' . (string) $user['last_name']),
                [
                    'workspace_name' => (string) $tenant['name'],
                    'first_name' => (string) $user['first_name'],
                    'verify_url' => rtrim((string) config('app.url', ''), '/') . '/verify-email/' . $token,
                    'expires_in' => $hours . ' hours',
                ],
            );
        });
    }

    /**
     * @return array{status: string, tenant_id?: int, user_id?: int}
     *         status is verified, used, expired or invalid
     */
    public function confirm(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return ['status' => 'invalid'];
        }

        return $this->db->transaction(function () use ($token): array {
            $row = $this->db->selectOne(
                'SELECT * FROM email_verifications WHERE token_hash = ? FOR UPDATE',
                [hash('sha256', $token)],
            );

            if ($row === null) {
                return ['status' => 'invalid'];
            }

            if ($row['used_at'] !== null) {
                return ['status' => 'used'];
            }

            $expires = strtotime((string) $row['expires_at'] . ' UTC');

            if ($expires === false || $expires <= time()) {
                return ['status' => 'expired'];
            }

            $userId = (int) $row['user_id'];
            $tenantId = (int) $row['tenant_id'];

            $this->db->table('email_verifications')->where('id', (int) $row['id'])
                ->update(['used_at' => gmdate('Y-m-d H:i:s')]);

            $this->db->statement(
                'UPDATE users SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()) '
                . 'WHERE id = ? AND email = ?',
                [$userId, (string) $row['email']],
            );

            $this->db->table('tenants')->where('id', $tenantId)->update(['awaiting_verification' => 0]);

            // Release what the workspace queued while it waited.
            $this->db->statement(
                'UPDATE notification_outbox SET status = ?, available_at = UTC_TIMESTAMP() '
                . 'WHERE tenant_id = ? AND status = ?',
                ['pending', $tenantId, NotificationOutboxRepository::HELD],
            );

            return ['status' => 'verified', 'tenant_id' => $tenantId, 'user_id' => $userId];
        });
    }

    /**
     * Deletes held emails of workspaces whose owner never confirmed: every
     * link the workspace was sent expired more than $days days ago. Mail of
     * confirmed workspaces is never 'held', and the tenant check keeps it so.
     *
     * @return int rows deleted
     */
    public function purgeAbandonedMail(int $days): int
    {
        $days = max(0, $days);

        return $this->db->statement(
            'DELETE o FROM notification_outbox o '
            . 'INNER JOIN tenants t ON t.id = o.tenant_id '
            . 'WHERE o.status = ? AND t.awaiting_verification = 1 '
            . 'AND EXISTS (SELECT 1 FROM email_verifications v WHERE v.tenant_id = t.id) '
            . 'AND NOT EXISTS (SELECT 1 FROM email_verifications v WHERE v.tenant_id = t.id '
            . 'AND v.expires_at > UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY)',
            [NotificationOutboxRepository::HELD],
        )->rowCount();
    }

    public function isAwaiting(int $tenantId): bool
    {
        $value = $this->db->table('tenants')->where('id', $tenantId)->value('awaiting_verification');

        return (int) $value === 1;
    }

    /**
     * The user who signed the workspace up, if they are still waiting.
     */
    public function pendingUserId(int $tenantId): ?int
    {
        $row = $this->db->selectOne(
            'SELECT user_id FROM email_verifications WHERE tenant_id = ? ORDER BY id DESC LIMIT 1',
            [$tenantId],
        );

        return $row === null ? null : (int) $row['user_id'];
    }

    private function hours(): int
    {
        return max(1, (int) config('security.signup.verification_hours', 48));
    }
}
