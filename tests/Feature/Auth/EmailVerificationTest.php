<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Mail\ArrayMailer;
use App\Mail\Mailer;
use App\Services\Notifications\OutboxWorker;
use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsWorkspaces;
use Tests\Support\SendsWorkspaceRequests;
use Tests\TestCase;

final class EmailVerificationTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsWorkspaces;
    use SendsWorkspaceRequests;

    public function test_sign_up_leaves_the_workspace_waiting_and_emails_a_hashed_single_link(): void
    {
        $result = $this->registerViaApi(['workspace_name' => 'Savannah Lodge']);
        $data = $result['body']['data'];
        $tenantId = (int) $data['workspace']['id'];
        $userId = (int) $data['user']['id'];

        $this->assertFalse($data['workspace']['email_verified']);
        $this->assertSame(1, (int) $this->tenant($tenantId)['awaiting_verification']);
        $this->assertNull($this->db()->table('users')->where('id', $userId)->value('email_verified_at'));

        $rows = $this->db()->table('email_verifications')->where('tenant_id', $tenantId)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($result['payload']['email'], $rows[0]['email']);
        $this->assertNull($rows[0]['used_at']);

        $outbox = $this->verificationMail($tenantId);
        $this->assertSame('pending', $outbox['status']);
        $this->assertSame($result['payload']['email'], $outbox['recipient_email']);

        $token = $this->tokenFrom($outbox);
        $this->assertSame(hash('sha256', $token), $rows[0]['token_hash']);
        $this->assertStringNotContainsString($token, (string) $rows[0]['token_hash']);
    }

    public function test_a_waiting_workspace_holds_its_emails_and_cannot_invite(): void
    {
        $result = $this->registerViaApi(['workspace_name' => 'Glee Hotel']);
        $tenantId = (int) $result['body']['data']['workspace']['id'];
        $slug = (string) $result['body']['data']['workspace']['slug'];

        $this->createPublicRequest($slug, ['subject' => 'Cold water']);
        $ticketMail = $this->db()->table('notification_outbox')
            ->where('tenant_id', $tenantId)
            ->where('event_type', 'ticket_created')
            ->first();
        $this->assertNotNull($ticketMail);
        $this->assertSame('held', $ticketMail['status']);

        // Earlier tests share the database; keep their queued mail out of this run.
        $this->db()->statement(
            "UPDATE notification_outbox SET status = 'sent' WHERE status = 'pending' AND tenant_id <> ?",
            [$tenantId],
        );

        $mailer = new ArrayMailer();
        $this->app->container()->instance(Mailer::class, $mailer);
        $this->app->container()->get(OutboxWorker::class)->work();

        $this->assertCount(1, $mailer->messages, 'Only the confirmation email goes out.');
        $this->assertSame($result['payload']['email'], $mailer->messages[0]->to);
        $this->assertStringContainsString('Confirm your email address', $mailer->messages[0]->subject);
        $this->assertSame('held', $this->db()->table('notification_outbox')->where('id', (int) $ticketMail['id'])->value('status'));

        // The sent row no longer carries the link.
        $sent = $this->verificationMail($tenantId);
        $this->assertSame('sent', $sent['status']);
        $this->assertStringNotContainsString('verify_url', (string) $sent['payload']);

        $invite = $this->apiPost('/api/v1/invitations', [
            'email' => $this->uniqueEmail('agent'),
            'role' => 'agent',
        ]);
        $this->assertSame(422, $invite->status(), $invite->content());
        $this->assertStringContainsString(
            'Confirm your email address before inviting teammates.',
            $this->jsonBody($invite)['error']['fields']['email'],
        );
        $this->assertSame(0, $this->db()->table('invitations')->where('tenant_id', $tenantId)->count());

        $home = $this->get('/app');
        $this->assertStringContainsString('Confirm your email address.', $home->content());
        $this->assertStringContainsString('Send the link again', $home->content());
    }

    public function test_the_link_confirms_the_email_releases_held_mail_and_works_once(): void
    {
        $result = $this->registerViaApi(['workspace_name' => 'Glee Hotel']);
        $tenantId = (int) $result['body']['data']['workspace']['id'];
        $userId = (int) $result['body']['data']['user']['id'];
        $this->createPublicRequest((string) $result['body']['data']['workspace']['slug']);
        $token = $this->tokenFrom($this->verificationMail($tenantId));

        $response = $this->get('/verify-email/' . $token);

        $this->assertSame(302, $response->status());
        $this->assertSame('/app', $response->header('Location'));
        $this->assertSame(0, (int) $this->tenant($tenantId)['awaiting_verification']);
        $this->assertNotNull($this->db()->table('users')->where('id', $userId)->value('email_verified_at'));
        $this->assertSame(0, $this->db()->table('notification_outbox')
            ->where('tenant_id', $tenantId)->where('status', 'held')->count());
        $this->assertSame('pending', $this->db()->table('notification_outbox')
            ->where('tenant_id', $tenantId)->where('event_type', 'ticket_created')->value('status'));
        $this->assertSame(1, $this->db()->table('audit_logs')
            ->where('tenant_id', $tenantId)->where('action', 'email.verified')->count());

        $home = $this->get('/app');
        $this->assertStringContainsString('Email confirmed.', $home->content());
        $this->assertStringNotContainsString('Send the link again', $home->content());

        $again = $this->get('/verify-email/' . $token);
        $this->assertSame(410, $again->status());
        $this->assertStringContainsString('This link was already used', $again->content());

        $invite = $this->apiPost('/api/v1/invitations', [
            'email' => $this->uniqueEmail('agent'),
            'role' => 'agent',
        ]);
        $this->assertSame(201, $invite->status(), $invite->content());
    }

    public function test_a_signed_out_visitor_can_confirm_and_is_sent_to_sign_in(): void
    {
        $result = $this->registerViaApi();
        $tenantId = (int) $result['body']['data']['workspace']['id'];
        $token = $this->tokenFrom($this->verificationMail($tenantId));
        $this->session->destroy();

        $response = $this->get('/verify-email/' . $token);

        $this->assertSame(302, $response->status());
        $this->assertSame('/login', $response->header('Location'));
        $this->assertSame(0, (int) $this->tenant($tenantId)['awaiting_verification']);
    }

    public function test_expired_and_unknown_links_change_nothing(): void
    {
        $result = $this->registerViaApi();
        $tenantId = (int) $result['body']['data']['workspace']['id'];
        $token = $this->tokenFrom($this->verificationMail($tenantId));

        $this->db()->statement(
            'UPDATE email_verifications SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE tenant_id = ?',
            [$tenantId],
        );

        $expired = $this->get('/verify-email/' . $token);
        $this->assertSame(410, $expired->status());
        $this->assertStringContainsString('This link has expired', $expired->content());

        $unknown = $this->get('/verify-email/' . str_repeat('a', 64));
        $this->assertSame(404, $unknown->status());

        $malformed = $this->get('/verify-email/not-a-token');
        $this->assertSame(404, $malformed->status());

        $this->assertSame(1, (int) $this->tenant($tenantId)['awaiting_verification']);
    }

    public function test_resend_replaces_the_old_link_and_is_rate_limited(): void
    {
        $result = $this->registerViaApi();
        $tenantId = (int) $result['body']['data']['workspace']['id'];
        $oldToken = $this->tokenFrom($this->verificationMail($tenantId));

        $resend = $this->webPost('/app/verify-email/resend');
        $this->assertSame(302, $resend->status());
        $this->assertSame('We sent a new link. Older links no longer work.', $this->flashed('success'));

        $this->assertSame(2, $this->db()->table('email_verifications')->where('tenant_id', $tenantId)->count());
        $this->assertSame(1, $this->db()->table('email_verifications')
            ->where('tenant_id', $tenantId)->whereNull('used_at')->count());

        $this->assertSame(410, $this->get('/verify-email/' . $oldToken)->status());

        $this->webPost('/app/verify-email/resend');
        $this->webPost('/app/verify-email/resend');
        $limited = $this->webPost('/app/verify-email/resend');
        $this->assertSame(302, $limited->status());
        $this->assertStringContainsString('We already sent a few links.', (string) $this->flashed('error'));
        $this->assertSame(4, $this->db()->table('email_verifications')->where('tenant_id', $tenantId)->count());

        $newest = $this->db()->selectOne(
            "SELECT payload FROM notification_outbox WHERE tenant_id = ? AND event_type = 'email_verification' "
            . 'ORDER BY id DESC LIMIT 1',
            [$tenantId],
        );
        $this->assertNotNull($newest);
        $this->assertSame(302, $this->get('/verify-email/' . $this->tokenFrom($newest))->status());

        $done = $this->webPost('/app/verify-email/resend');
        $this->assertSame(302, $done->status());
        $this->assertSame('Your email is already confirmed.', $this->flashed('success'));
    }

    public function test_web_sign_up_tells_the_owner_to_check_their_email(): void
    {
        $this->get('/register');
        $token = (string) $this->session->get('_token');
        $payload = $this->registrationPayload(['workspace_name' => 'Glee Hotel']);

        $response = $this->post('/register', $payload + ['_token' => $token], [
            'Referer' => 'http://localhost/register',
        ]);
        $this->assertSame('/app', $response->header('Location'));

        $content = $this->get('/app')->content();
        $this->assertStringContainsString('We sent a link to ' . $payload['email'], $content);
        $this->assertStringContainsString('Confirm your email address.', $content);
    }

    public function test_workspaces_made_outside_public_sign_up_are_not_held(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $other = $this->addWorkspaceForUser($fixture['user_id'], 'Savannah Lodge');

        $this->assertSame(0, (int) $this->tenant($fixture['tenant_id'])['awaiting_verification']);
        $this->assertSame(0, (int) $this->tenant((int) $other)['awaiting_verification']);
    }

    /**
     * @return array<string, mixed>
     */
    private function tenant(int $tenantId): array
    {
        $tenant = $this->db()->table('tenants')->where('id', $tenantId)->first();
        $this->assertNotNull($tenant);

        return $tenant;
    }

    /**
     * @return array<string, mixed>
     */
    private function verificationMail(int $tenantId): array
    {
        $row = $this->db()->selectOne(
            "SELECT * FROM notification_outbox WHERE tenant_id = ? AND event_type = 'email_verification' "
            . 'ORDER BY id DESC LIMIT 1',
            [$tenantId],
        );
        $this->assertNotNull($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function tokenFrom(array $row): string
    {
        $payload = json_decode((string) $row['payload'], true);
        $this->assertIsArray($payload);
        $url = (string) ($payload['verify_url'] ?? '');
        $this->assertStringStartsWith('http://localhost/verify-email/', $url);

        return substr($url, strlen('http://localhost/verify-email/'));
    }

    private function flashed(string $key): mixed
    {
        return $this->session->get($key);
    }
}
