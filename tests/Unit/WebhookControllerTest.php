<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Settings\Credentials;
use Lidmo\Tests\Support\InMemorySendLog;
use Lidmo\Webhook\SignatureVerifier;
use Lidmo\Webhook\WebhookController;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

require_once __DIR__ . '/Stubs/WP_REST.php';

final class WebhookControllerTest extends TestCase
{
    private const SECRET = 'whsec_unit';

    /** @var InMemorySendLog */
    private $log;
    /** @var array<string, mixed> */
    private $transients = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->transients = [];
        Functions\when('get_option')->justReturn(self::SECRET);
        Functions\when('get_transient')->alias(function ($key) {
            return $this->transients[$key] ?? false;
        });
        Functions\when('set_transient')->alias(function ($key, $value) {
            $this->transients[$key] = $value;
            return true;
        });
        $this->log = new InMemorySendLog();
        $this->log->insertPending(['client_reference' => 'ref-wh']);
        $this->log->advanceState('ref-wh', 'accepted');
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @param mixed $id */
    private function body($id = 'evt-1', string $status = 'delivered'): string
    {
        $envelope = [
            'type' => 'message.status',
            'data' => ['client_reference' => 'ref-wh', 'status' => $status],
        ];
        if (null !== $id) {
            $envelope['id'] = $id;
        }

        return (string) json_encode($envelope);
    }

    /** @param array<string, string> $extraHeaders */
    private function deliver(string $body, ?int $t = null, array $extraHeaders = []): WP_REST_Response
    {
        $t       = $t ?? time();
        $headers = $extraHeaders + [
            'x-lidmo-signature' => 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, self::SECRET),
        ];
        $controller = new WebhookController(new Credentials(), $this->log, new SignatureVerifier());

        return $controller->handle(new WP_REST_Request($body, $headers));
    }

    private function state(): string
    {
        return $this->log->rows['ref-wh']['state'];
    }

    public function test_valid_delivery_advances_log_and_records_body_id(): void
    {
        $res = $this->deliver($this->body());

        $this->assertSame(200, $res->get_status());
        $this->assertSame(['status' => 'processed'], $res->get_data());
        $this->assertSame('delivered', $this->state());
        $this->assertArrayHasKey('lidmo_wh_evt_' . md5('evt-1'), $this->transients);
    }

    public function test_replay_with_same_body_id_and_fresh_signature_is_duplicate(): void
    {
        $now = time();
        $this->deliver($this->body('evt-1', 'delivered'), $now - 10, ['x-lidmo-event-id' => 'hdr-a']);

        // Different status proves no second processing; a different (unsigned)
        // event-id header must not defeat the dedup.
        $res = $this->deliver($this->body('evt-1', 'read'), $now, ['x-lidmo-event-id' => 'hdr-b']);

        $this->assertSame(['status' => 'duplicate'], $res->get_data());
        $this->assertSame('delivered', $this->state());
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableIds(): array
    {
        return ['missing' => [null], 'empty' => [''], 'not a string' => [123]];
    }

    /** @param mixed $id */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableIds')]
    public function test_delivery_without_a_string_body_id_is_rejected($id): void
    {
        $res = $this->deliver($this->body($id), null, ['x-lidmo-event-id' => 'hdr-a']);

        $this->assertSame(400, $res->get_status());
        $this->assertSame('accepted', $this->state());
        $this->assertSame([], $this->transients);
    }

    public function test_legacy_signature_headers_are_rejected(): void
    {
        $body       = $this->body();
        $controller = new WebhookController(new Credentials(), $this->log, new SignatureVerifier());

        $res = $controller->handle(new WP_REST_Request($body, [
            'x-lidmo-signature-256' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
            'x-lidmo-timestamp'     => (string) time(),
        ]));

        $this->assertSame(401, $res->get_status());
        $this->assertSame('accepted', $this->state());
    }
}
