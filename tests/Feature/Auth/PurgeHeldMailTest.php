<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Console\Commands\PurgeHeldMailCommand;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class PurgeHeldMailTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsWorkspaces;

    public function test_it_deletes_only_held_mail_of_sign_ups_that_never_confirmed(): void
    {
        $abandoned = $this->signUpWithHeldMail();
        $recent = $this->signUpWithHeldMail();
        $resent = $this->signUpWithHeldMail();
        $confirmed = $this->signUpWithHeldMail();

        $this->expireLinks($abandoned, 8);
        $this->expireLinks($recent, 2);

        // An old link expired long ago, but a newer one is still live.
        $this->expireLinks($resent, 30);
        $this->db()->table('email_verifications')->insert([
            'user_id' => (int) $this->db()->table('email_verifications')->where('tenant_id', $resent)->value('user_id'),
            'tenant_id' => $resent,
            'email' => 'owner@example.co.ke',
            'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        // Confirmed long ago: its mail was released and must stay.
        $token = $this->tokenFor($confirmed);
        $this->assertSame(302, $this->get('/verify-email/' . $token)->status());
        $this->expireLinks($confirmed, 60);

        $records = [];
        $this->app->container()->instance(LoggerInterface::class, $this->collectingLogger($records));

        /** @var PurgeHeldMailCommand $command */
        $command = $this->app->container()->get(PurgeHeldMailCommand::class);
        ob_start();
        $exit = $command->handle([]);
        ob_end_clean();

        $this->assertSame(0, $exit);
        $this->assertSame(0, $this->heldCount($abandoned));
        $this->assertSame(1, $this->heldCount($recent));
        $this->assertSame(1, $this->heldCount($resent));
        $this->assertSame(1, $this->db()->table('notification_outbox')
            ->where('tenant_id', $confirmed)->where('event_type', 'ticket_created')->where('status', 'pending')->count());

        // The confirmation email itself was never held, so it stays.
        $this->assertSame(1, $this->db()->table('notification_outbox')
            ->where('tenant_id', $abandoned)->where('event_type', 'email_verification')->count());

        $this->assertCount(1, $records);
        $this->assertSame(1, $records[0]['context']['deleted']);
        $this->assertSame(7, $records[0]['context']['days_after_expiry']);
    }

    public function test_the_wait_comes_from_the_env_setting_or_the_days_option(): void
    {
        $tenantId = $this->signUpWithHeldMail();
        $this->expireLinks($tenantId, 3);

        $this->app->container()->get('config')->set('security.signup.held_mail_days', 5);
        $command = $this->app->container()->get(PurgeHeldMailCommand::class);

        ob_start();
        $command->handle([]);
        ob_end_clean();
        $this->assertSame(1, $this->heldCount($tenantId));

        ob_start();
        $command->handle(['--days=2']);
        ob_end_clean();
        $this->assertSame(0, $this->heldCount($tenantId));
    }

    private function signUpWithHeldMail(): int
    {
        $result = $this->registerViaApi();
        $tenantId = (int) $result['body']['data']['workspace']['id'];
        $this->createPublicRequest((string) $result['body']['data']['workspace']['slug']);
        $this->assertSame(1, $this->heldCount($tenantId));
        $this->session->destroy();

        return $tenantId;
    }

    private function expireLinks(int $tenantId, int $daysAgo): void
    {
        $this->db()->statement(
            'UPDATE email_verifications SET expires_at = UTC_TIMESTAMP() - INTERVAL ' . $daysAgo . ' DAY WHERE tenant_id = ?',
            [$tenantId],
        );
    }

    private function heldCount(int $tenantId): int
    {
        return $this->db()->table('notification_outbox')
            ->where('tenant_id', $tenantId)->where('status', 'held')->count();
    }

    private function tokenFor(int $tenantId): string
    {
        $payload = json_decode((string) $this->db()->table('notification_outbox')
            ->where('tenant_id', $tenantId)->where('event_type', 'email_verification')->value('payload'), true);

        return substr((string) $payload['verify_url'], strlen('http://localhost/verify-email/'));
    }

    /**
     * @param list<array{message: string, context: array<string, mixed>}> $records
     */
    private function collectingLogger(array &$records): LoggerInterface
    {
        return new class ($records) extends AbstractLogger {
            /** @param list<array{message: string, context: array<string, mixed>}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }
}
