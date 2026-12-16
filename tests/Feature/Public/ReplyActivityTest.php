<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsTickets;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class ReplyActivityTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsTickets;
    use BuildsWorkspaces;

    public function test_a_requester_reply_on_a_resolved_ticket_reopens_it(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);
        $resolved = $this->db()->selectOne("SELECT id FROM ticket_statuses WHERE code = 'resolved'");
        $this->db()->statement(
            'UPDATE tickets SET status_id = ?, resolved_at = UTC_TIMESTAMP() WHERE tenant_id = ?',
            [(int) $resolved['id'], $fixture['tenant_id']],
        );

        $reply = $this->replyViaApi($token, 'The shower is still cold this morning.');
        $this->assertSame(201, $reply->status(), $reply->content());

        $row = $this->db()->selectOne(
            'SELECT st.code, t.resolved_at FROM tickets t JOIN ticket_statuses st ON st.id = t.status_id WHERE t.tenant_id = ?',
            [$fixture['tenant_id']],
        );
        $this->assertSame('in_progress', $row['code']);
        $this->assertNull($row['resolved_at']);

        $event = $this->db()->selectOne(
            "SELECT old_value FROM ticket_events WHERE tenant_id = ? AND event_type = 'status_changed' ORDER BY id DESC LIMIT 1",
            [$fixture['tenant_id']],
        );
        $this->assertStringContainsString('resolved', (string) $event['old_value']);
    }

    public function test_every_new_message_counts_as_ticket_activity(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);
        $stale = '2020-01-01 00:00:00';

        $this->db()->statement('UPDATE tickets SET updated_at = ? WHERE tenant_id = ?', [$stale, $fixture['tenant_id']]);
        $this->assertSame(201, $this->replyViaApi($token, 'Any news on this?')->status());
        $this->assertNotSame($stale, (string) $this->ticketRow($fixture['tenant_id'], 1)['updated_at']);

        $this->db()->statement('UPDATE tickets SET updated_at = ? WHERE tenant_id = ?', [$stale, $fixture['tenant_id']]);
        $note = $this->apiPost('/api/v1/tickets/' . $created['reference'] . '/messages', [
            'visibility' => 'internal',
            'body' => 'Checked the boiler.',
        ]);
        $this->assertSame(201, $note->status(), $note->content());
        $this->assertNotSame($stale, (string) $this->ticketRow($fixture['tenant_id'], 1)['updated_at']);
    }
}
