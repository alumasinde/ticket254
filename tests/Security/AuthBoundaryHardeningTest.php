<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Core\Request;
use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsTickets;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class AuthBoundaryHardeningTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsTickets;
    use BuildsWorkspaces;

    public function test_a_cross_site_html_form_cannot_sign_a_browser_in_through_the_api(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $this->post('/api/v1/auth/logout');
        $this->session->destroy();

        $form = $this->post('/api/v1/auth/login', [
            'email' => $fixture['email'],
            'password' => $fixture['password'],
        ], ['Accept' => 'text/html,application/xhtml+xml']);

        $this->assertSame(415, $form->status(), $form->content());
        $this->assertNull($this->sessionAuth(), 'A form post must not start a session.');

        $crossSite = $this->post('/api/v1/auth/login', [
            'email' => $fixture['email'],
            'password' => $fixture['password'],
        ], ['Accept' => 'application/json', 'Sec-Fetch-Site' => 'cross-site']);

        $this->assertSame(403, $crossSite->status(), $crossSite->content());
        $this->assertNull($this->sessionAuth());

        $this->assertSame(200, $this->loginAs($fixture)->status());
        $this->assertNotNull($this->sessionAuth());
    }

    public function test_registration_and_invitation_acceptance_refuse_html_form_posts(): void
    {
        $register = $this->post('/api/v1/auth/register', $this->registrationPayload());
        $this->assertSame(415, $register->status(), $register->content());

        $accept = $this->post('/api/v1/invitations/accept', ['token' => str_repeat('a', 64)]);
        $this->assertSame(415, $accept->status(), $accept->content());
    }

    public function test_a_tracking_link_does_not_open_on_another_workspaces_custom_domain(): void
    {
        $owner = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($owner['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);

        $other = $this->registerWorkspaceFixture('Savannah Lodge');
        $this->db()->table('tenant_domains')->insert([
            'tenant_id' => $other['tenant_id'],
            'domain' => 'help.savannah.test',
            'status' => 'active',
            'verification_token' => str_repeat('b', 32),
        ]);

        $foreign = $this->app->handle(Request::create('GET', '/api/v1/track/' . $token, [], [
            'Accept' => 'application/json',
            'Host' => 'help.savannah.test',
        ]));
        $this->assertSame(404, $foreign->status(), $foreign->content());

        $page = $this->app->handle(Request::create('GET', '/track/' . $token, [], ['Host' => 'HELP.savannah.test:443']));
        $this->assertSame(404, $page->status());

        $home = $this->app->handle(Request::create('GET', '/api/v1/track/' . $token, [], [
            'Accept' => 'application/json',
            'Host' => 'localhost',
        ]));
        $this->assertSame(200, $home->status(), $home->content());
    }

    public function test_a_tracking_link_expires_long_after_the_ticket_is_closed(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);
        $closed = $this->db()->selectOne("SELECT id FROM ticket_statuses WHERE code = 'closed'");

        $this->db()->statement(
            'UPDATE tickets SET status_id = ?, closed_at = UTC_TIMESTAMP() - INTERVAL 10 DAY WHERE tenant_id = ?',
            [(int) $closed['id'], $fixture['tenant_id']],
        );
        $this->assertSame(200, $this->trackViaApi($token)->status(), 'Recently closed tickets stay visible.');

        $this->db()->statement(
            'UPDATE tickets SET closed_at = UTC_TIMESTAMP() - INTERVAL 91 DAY WHERE tenant_id = ?',
            [$fixture['tenant_id']],
        );
        $this->assertSame(404, $this->trackViaApi($token)->status());
    }

    public function test_malformed_tracking_tokens_are_rejected_without_a_lookup(): void
    {
        $this->assertSame(404, $this->trackViaApi('not-a-token')->status());
        $this->assertSame(404, $this->trackViaApi(str_repeat('z', 64))->status());
    }
}
