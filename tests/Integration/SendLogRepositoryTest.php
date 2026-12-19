<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Persistence\SendLogRepository;
use Lidmo\Plugin;
use WP_UnitTestCase;

final class SendLogRepositoryTest extends WP_UnitTestCase
{
    /** @var SendLogRepository */
    private $repo;

    public function set_up(): void
    {
        parent::set_up();
        delete_option('lidmo_schema_version');
        Plugin::activate();
        $this->repo = new SendLogRepository();
    }

    private function row(string $ref = 'ref-1', array $over = []): array
    {
        return array_merge([
            'client_reference'   => $ref,
            'rule_id'            => 7,
            'trigger_id'         => 'wc_order_paid',
            'recipient_masked'   => '+55 11 *****-**21',
            'sender_external_id' => 'sender-1',
            'template_name'      => 'order_paid',
        ], $over);
    }

    private function rowCount(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'lidmo_send_log');
    }

    public function test_insert_pending_stores_row_with_masked_recipient_as_given(): void
    {
        $this->assertTrue($this->repo->insertPending($this->row()));

        $r = $this->repo->findByClientReference('ref-1');
        $this->assertSame('pending', $r['state']);
        $this->assertSame('+55 11 *****-**21', $r['recipient_masked']);
        $this->assertSame(0, $r['attempts']);
        $this->assertNull($r['provider_message_id']);
        $this->assertSame(7, $r['rule_id']);
    }

    public function test_payload_round_trips_and_defaults_to_null(): void
    {
        $json = json_encode(['to' => '5511912344321', 'template' => ['name' => 'n']]);
        $this->assertTrue($this->repo->insertPending($this->row('with', ['payload' => $json])));
        $this->assertTrue($this->repo->insertPending($this->row('without')));

        $this->assertSame($json, $this->repo->findByClientReference('with')['payload']);
        $this->assertNull($this->repo->findByClientReference('without')['payload']);
    }

    public function test_claim_is_atomic_and_advance_works_from_sending(): void
    {
        $json = json_encode(['to' => '5511912344321']);
        $this->repo->insertPending($this->row('c1', ['payload' => $json]));

        $this->assertTrue($this->repo->claim('c1'));
        $this->assertFalse($this->repo->claim('c1'));
        $r = $this->repo->findByClientReference('c1');
        $this->assertSame('sending', $r['state']);
        $this->assertSame($json, $r['payload']);

        $this->repo->advanceState('c1', 'accepted');
        $r = $this->repo->findByClientReference('c1');
        $this->assertSame('accepted', $r['state']);
        $this->assertNull($r['payload']);
        $this->assertFalse($this->repo->claim('c1'));
    }

    public function test_release_returns_sending_row_to_pending_for_retry(): void
    {
        $json = json_encode(['to' => '5511912344321']);
        $this->repo->insertPending($this->row('c2', ['payload' => $json]));
        $this->repo->claim('c2');
        $this->repo->release('c2');

        $r = $this->repo->findByClientReference('c2');
        $this->assertSame('pending', $r['state']);
        $this->assertSame($json, $r['payload']);
        $this->assertTrue($this->repo->claim('c2'));
    }

    public function test_failed_scrubs_payload(): void
    {
        $this->repo->insertPending($this->row('c3', ['payload' => '{"to":"1"}']));
        $this->repo->claim('c3');
        $this->repo->advanceState('c3', 'failed', ['error_title' => 'x']);

        $r = $this->repo->findByClientReference('c3');
        $this->assertSame('failed', $r['state']);
        $this->assertNull($r['payload']);
    }

    public function test_delivered_scrubs_payload_but_sending_keeps_it(): void
    {
        $this->repo->insertPending($this->row('c4', ['payload' => '{"to":"1"}']));
        $this->repo->claim('c4');
        $this->assertNotNull($this->repo->findByClientReference('c4')['payload']);

        $this->repo->advanceState('c4', 'delivered', ['provider_message_id' => 'wamid.X']);

        $r = $this->repo->findByClientReference('c4');
        $this->assertSame('delivered', $r['state']);
        $this->assertNull($r['payload']);
    }

    public function test_invalid_row_is_stored_with_reason_and_stays_invalid(): void
    {
        $this->assertTrue($this->repo->insertPending($this->row('bad', ['state' => 'invalid', 'error_title' => 'invalid phone number'])));

        $r = $this->repo->findByClientReference('bad');
        $this->assertSame('invalid', $r['state']);
        $this->assertSame('invalid phone number', $r['error_title']);
        $this->repo->advanceState('bad', 'accepted');
        $this->assertSame('invalid', $this->repo->findByClientReference('bad')['state']);
    }

    public function test_duplicate_client_reference_returns_false_and_keeps_one_row(): void
    {
        $this->assertTrue($this->repo->insertPending($this->row()));
        $this->assertFalse($this->repo->insertPending($this->row('ref-1', ['template_name' => 'other'])));

        $this->assertSame(1, $this->rowCount());
        $this->assertSame('order_paid', $this->repo->findByClientReference('ref-1')['template_name']);
    }

    public function test_find_missing_returns_null(): void
    {
        $this->assertNull($this->repo->findByClientReference('nope'));
    }

    public function test_advance_state_moves_forward_and_merges_extra(): void
    {
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'accepted', ['provider_message_id' => 'wamid.X']);
        $this->repo->advanceState('ref-1', 'delivered');

        $r = $this->repo->findByClientReference('ref-1');
        $this->assertSame('delivered', $r['state']);
        $this->assertSame('wamid.X', $r['provider_message_id']);
    }

    public function test_advance_state_never_regresses(): void
    {
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'delivered');
        $this->repo->advanceState('ref-1', 'sent');
        $this->repo->advanceState('ref-1', 'delivered');

        $this->assertSame('delivered', $this->repo->findByClientReference('ref-1')['state']);
    }

    public function test_terminal_state_is_never_overwritten(): void
    {
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'failed', ['error_code' => 'E1', 'error_title' => 'Boom']);
        $this->repo->advanceState('ref-1', 'sent');
        $this->repo->advanceState('ref-1', 'invalid');

        $r = $this->repo->findByClientReference('ref-1');
        $this->assertSame('failed', $r['state']);
        $this->assertSame('E1', $r['error_code']);
        $this->assertSame('Boom', $r['error_title']);
    }

    public function test_terminal_overrides_progressive(): void
    {
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'sent');
        $this->repo->advanceState('ref-1', 'failed');

        $this->assertSame('failed', $this->repo->findByClientReference('ref-1')['state']);
    }

    public function test_unknown_state_is_ignored(): void
    {
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'bogus');
        $this->assertSame('pending', $this->repo->findByClientReference('ref-1')['state']);
    }

    public function test_bump_attempts_increments(): void
    {
        $this->repo->insertPending($this->row());

        $this->assertSame(1, $this->repo->bumpAttempts('ref-1'));
        $this->assertSame(2, $this->repo->bumpAttempts('ref-1'));
        $this->assertSame(2, $this->repo->findByClientReference('ref-1')['attempts']);
    }

    public function test_paginate_orders_newest_first_with_totals(): void
    {
        global $wpdb;
        foreach (['a', 'b', 'c'] as $i => $ref) {
            $this->repo->insertPending($this->row($ref));
            $wpdb->update($wpdb->prefix . 'lidmo_send_log', ['created_at' => '2026-01-0' . ($i + 1) . ' 10:00:00'], ['client_reference' => $ref]);
        }

        $p1 = $this->repo->paginate(1, 2);
        $p2 = $this->repo->paginate(2, 2);

        $this->assertSame(3, $p1['total']);
        $this->assertSame(1, $p1['page']);
        $this->assertSame(2, $p1['per_page']);
        $this->assertSame(['c', 'b'], array_column($p1['items'], 'client_reference'));
        $this->assertSame(['a'], array_column($p2['items'], 'client_reference'));
    }

    public function test_paginate_clamps_per_page(): void
    {
        $this->assertSame(100, $this->repo->paginate(1, 5000)['per_page']);
        $this->assertSame(1, $this->repo->paginate(0, 0)['page']);
    }

    public function test_advance_to_pending_is_safe_noop(): void
    {
        global $wpdb;
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'sent');
        $wpdb->last_error = '';

        $this->repo->advanceState('ref-1', 'pending');

        $this->assertSame('', $wpdb->last_error);
        $this->assertSame('sent', $this->repo->findByClientReference('ref-1')['state']);
    }

    public function test_delivered_to_read_succeeds(): void
    {
        $this->repo->insertPending($this->row());
        $this->repo->advanceState('ref-1', 'delivered');
        $this->repo->advanceState('ref-1', 'read');

        $this->assertSame('read', $this->repo->findByClientReference('ref-1')['state']);
    }

    public function test_non_duplicate_insert_error_throws(): void
    {
        global $wpdb;
        $mode = $wpdb->get_var('SELECT @@SESSION.sql_mode');
        $wpdb->query("SET SESSION sql_mode='STRICT_ALL_TABLES'");
        try {
            $this->expectException(\RuntimeException::class);
            $this->repo->insertPending($this->row(str_repeat('x', 400)));
        } finally {
            $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', (string) $mode));
        }
    }
}
