<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Persistence\SendLogRepository;
use Lidmo\Plugin;
use Lidmo\Settings\Credentials;
use WP_REST_Request;
use WP_UnitTestCase;

final class WebhookRouteTest extends WP_UnitTestCase
{
    /** @var SendLogRepository */
    private $repo;
    /** @var string */
    private $secret;

    public function set_up(): void
    {
        parent::set_up();
        delete_option('lidmo_schema_version');
        Plugin::activate();
        $this->repo   = new SendLogRepository();
        $this->secret = (new Credentials())->getWebhookSecret();
        $this->repo->insertPending([
            'client_reference' => 'ref-wh', 'rule_id' => 1, 'trigger_id' => 't',
            'recipient_masked' => '+55 11 *****-**21', 'sender_external_id' => 's', 'template_name' => 'n',
            'payload' => '{"to":"5500000000000"}',
        ]);
        $this->repo->advanceState('ref-wh', 'accepted');
        // Ensure the route is registered on a fresh server.
        global $wp_rest_server;
        $wp_rest_server = null;
        (new Plugin())->register();
        rest_get_server();
    }

    private function body(array $data = [], string $type = 'message.status', string $id = 'evt-1'): string
    {
        return (string) json_encode([
            'id' => $id, 'type' => $type, 'channel' => 'whatsapp', 'tenant_id' => 't',
            'asset' => 'a', 'occurred_at' => '2026-12-18T10:00:00Z',
            'data' => array_merge([
                'provider_message_id' => 'wamid.SYNTH1', 'status' => 'delivered',
                'client_reference' => 'ref-wh', 'timestamp' => time(),
            ], $data),
        ]);
    }

    private function post(string $body, ?string $sig = null, ?int $ts = null): \WP_REST_Response
    {
        $ts  = $ts ?? time();
        $req = new WP_REST_Request('POST', '/lidmo/v1/webhook');
        $req->set_body($body);
        $req->set_header('content-type', 'application/json');
        $req->set_header('x-lidmo-signature', $sig ?? 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, $this->secret));

        return rest_do_request($req);
    }

    public function test_valid_delivery_advances_state_scrubs_payload_and_stores_provider_id(): void
    {
        $res = $this->post($this->body());

        $this->assertSame(200, $res->get_status());
        $row = $this->repo->findByClientReference('ref-wh');
        $this->assertSame('delivered', $row['state']);
        $this->assertSame('wamid.SYNTH1', $row['provider_message_id']);
        $this->assertNull($row['payload']);
    }

    public function test_failed_status_records_error(): void
    {
        $this->post($this->body(['status' => 'failed', 'error_code' => '131026', 'error_title' => 'Undeliverable']));

        $row = $this->repo->findByClientReference('ref-wh');
        $this->assertSame('failed', $row['state']);
        $this->assertSame('131026', $row['error_code']);
        $this->assertSame('Undeliverable', $row['error_title']);
    }

    public function test_invalid_signature_is_401_and_state_unchanged(): void
    {
        $res = $this->post($this->body(), 't=' . time() . ',v1=' . str_repeat('0', 64));

        $this->assertSame(401, $res->get_status());
        $this->assertSame('accepted', $this->repo->findByClientReference('ref-wh')['state']);
    }

    public function test_stale_timestamp_is_401(): void
    {
        $res = $this->post($this->body(), null, time() - 1000);

        $this->assertSame(401, $res->get_status());
        $this->assertSame('accepted', $this->repo->findByClientReference('ref-wh')['state']);
    }

    public function test_same_event_id_processed_once(): void
    {
        $this->post($this->body(['status' => 'delivered'], 'message.status', 'evt-dup'), null, time() - 10);
        $this->assertSame('delivered', $this->repo->findByClientReference('ref-wh')['state']);

        // Same body id replayed (freshly signed) with a different status must be a no-op: a
        // second processing would have moved the row to "read".
        $res = $this->post($this->body(['status' => 'read'], 'message.status', 'evt-dup'));

        $this->assertSame(200, $res->get_status());
        $this->assertSame('delivered', $this->repo->findByClientReference('ref-wh')['state']);

        $this->post($this->body(['status' => 'read'], 'message.status', 'evt-new'));
        $this->assertSame('read', $this->repo->findByClientReference('ref-wh')['state']);
    }

    public function test_body_without_id_is_400_and_state_unchanged(): void
    {
        $res = $this->post($this->body([], 'message.status', ''));

        $this->assertSame(400, $res->get_status());
        $this->assertSame('accepted', $this->repo->findByClientReference('ref-wh')['state']);
    }

    public function test_unknown_client_reference_is_200_noop(): void
    {
        $res = $this->post($this->body(['client_reference' => 'nope']));

        $this->assertSame(200, $res->get_status());
        $this->assertSame('accepted', $this->repo->findByClientReference('ref-wh')['state']);
    }

    public function test_other_event_type_is_ignored_with_200(): void
    {
        $res = $this->post($this->body([], 'something.else'));

        $this->assertSame(200, $res->get_status());
        $this->assertSame('accepted', $this->repo->findByClientReference('ref-wh')['state']);
    }
}
