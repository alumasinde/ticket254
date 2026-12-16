<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsTickets;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class TrackingPageUxTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsTickets;
    use BuildsWorkspaces;

    public function test_message_times_use_the_workspace_time_zone(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);
        $this->db()->statement("UPDATE tenants SET timezone = 'Africa/Nairobi' WHERE id = ?", [$fixture['tenant_id']]);

        $this->apiPost('/api/v1/tickets/' . $created['reference'] . '/messages', [
            'visibility' => 'public',
            'body' => 'A plumber is on the way.',
        ]);
        $this->db()->statement(
            "UPDATE ticket_messages SET created_at = '2026-01-05 07:00:00' WHERE tenant_id = ?",
            [$fixture['tenant_id']],
        );

        $page = $this->trackingPage($token)->content();

        $this->assertStringContainsString('5 Jan 2026, 10:00', $page, '07:00 UTC is 10:00 in Nairobi.');
        $this->assertStringContainsString('EAT', $page);
    }

    public function test_the_page_explains_the_status_and_guards_against_double_sends(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);

        $page = $this->trackingPage($token)->content();

        $this->assertStringContainsString('We have your request.', $page);
        $this->assertStringContainsString('data-submit-once', $page);
        $this->assertStringContainsString('data-copy="' . $created['reference'] . '"', $page);
        $this->assertStringContainsString('assets/js/forms.js', $page);

        $swahili = $this->get('/track/' . $token . '?lang=sw')->content();
        $this->assertStringContainsString('<html lang="sw"', $swahili);
        $this->assertStringContainsString('Tumepokea ombi lako.', $swahili);
    }

    public function test_turned_off_replies_are_explained_differently_from_a_closed_ticket(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);
        $this->db()->statement(
            "UPDATE tenants SET settings_json = JSON_SET(COALESCE(settings_json, '{}'), '$.allow_requester_replies', false) WHERE id = ?",
            [$fixture['tenant_id']],
        );

        $page = $this->trackingPage($token)->content();

        $this->assertStringContainsString('Replies through this page are turned off.', $page);
        $this->assertStringNotContainsString('This request is closed.', $page);
    }

    public function test_the_request_form_guards_against_double_submits(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');

        $page = $this->publicFormPage($fixture['slug'])->content();

        $this->assertStringContainsString('data-submit-once', $page);
        $this->assertStringContainsString('data-busy-label="Sending…"', $page);
    }
}
