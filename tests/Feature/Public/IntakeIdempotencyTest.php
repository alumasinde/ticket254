<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Core\Request;
use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsTickets;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class IntakeIdempotencyTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsTickets;
    use BuildsWorkspaces;

    protected function tearDown(): void
    {
        $this->cleanupTempUploads();
        parent::tearDown();
    }

    private function ticketCount(int $tenantId): int
    {
        return (int) $this->db()->selectOne('SELECT COUNT(*) AS n FROM tickets WHERE tenant_id = ?', [$tenantId])['n'];
    }

    public function test_a_resubmitted_form_returns_the_same_ticket(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $key = bin2hex(random_bytes(16));

        $first = $this->createPublicRequest($fixture['slug'], ['intake_key' => $key]);
        $second = $this->createPublicRequest($fixture['slug'], ['intake_key' => $key]);

        $this->assertSame($first['reference'], $second['reference']);
        $this->assertSame(1, $this->ticketCount($fixture['tenant_id']));
        $this->assertSame(200, $this->trackViaApi($this->tokenFromUrl($second['tracking_url']))->status());
        $this->assertSame(200, $this->trackViaApi($this->tokenFromUrl($first['tracking_url']))->status());
    }

    public function test_the_api_honours_the_idempotency_key_header(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $headers = ['Accept' => 'application/json', 'Idempotency-Key' => 'retry-' . bin2hex(random_bytes(8))];
        $uri = '/api/v1/public/workspaces/' . $fixture['slug'] . '/tickets';

        $first = $this->app->handle(Request::create('POST', $uri, $this->publicPayload(), $headers));
        $second = $this->app->handle(Request::create('POST', $uri, $this->publicPayload(), $headers));

        $this->assertSame(201, $first->status(), $first->content());
        $this->assertSame(201, $second->status(), $second->content());
        $this->assertSame(
            $this->jsonBody($first)['data']['reference'],
            $this->jsonBody($second)['data']['reference'],
        );
        $this->assertSame(1, $this->ticketCount($fixture['tenant_id']));
    }

    public function test_a_reused_key_with_another_email_does_not_reveal_the_first_ticket(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $key = bin2hex(random_bytes(16));

        $first = $this->createPublicRequest($fixture['slug'], ['intake_key' => $key]);
        $other = $this->submitPublicRequest($fixture['slug'], [
            'intake_key' => $key,
            'requester_email' => 'someone.else@example.co.ke',
        ]);

        $this->assertSame(201, $other->status(), $other->content());
        $this->assertSame(2, $this->ticketCount($fixture['tenant_id']));
        $this->assertStringNotContainsString($first['reference'], $other->content());
    }

    public function test_short_or_odd_keys_are_ignored(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');

        $this->createPublicRequest($fixture['slug'], ['intake_key' => 'short']);
        $this->createPublicRequest($fixture['slug'], ['intake_key' => 'short']);

        $this->assertSame(2, $this->ticketCount($fixture['tenant_id']));
    }

    public function test_the_request_form_carries_a_fresh_key(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');

        $page = $this->publicFormPage($fixture['slug']);

        $this->assertMatchesRegularExpression('/name="intake_key" value="[0-9a-f]{32}"/', $page->content());
    }
}
