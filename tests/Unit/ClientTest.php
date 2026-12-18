<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Api\ApiException;
use Lidmo\Api\Client;
use Lidmo\Settings\Credentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @var array<string, mixed> */
    private $options = [];

    /** @var array<int, array{method: string, url: string, args: array}> */
    private $calls = [];

    /** @var mixed */
    private $response;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        $this->calls    = [];
        $this->response = ['code' => 200, 'body' => '{"data":[]}'];
        $this->options  = [
            'lidmo_api_key'      => 'sk_test_key',
            'lidmo_api_base_url' => 'https://api.example.test/',
        ];

        Functions\when('get_option')->alias(function ($name, $default = false) {
            return array_key_exists($name, $this->options) ? $this->options[$name] : $default;
        });
        Functions\when('wp_json_encode')->alias(static function ($data) {
            return json_encode($data);
        });
        Functions\when('is_wp_error')->alias(static function ($thing) {
            return $thing instanceof \stdClass && isset($thing->is_error);
        });
        Functions\when('wp_remote_retrieve_response_code')->alias(static function ($r) {
            return $r['code'];
        });
        Functions\when('wp_remote_retrieve_body')->alias(static function ($r) {
            return $r['body'];
        });
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            $this->calls[] = ['method' => 'GET', 'url' => $url, 'args' => $args];
            return $this->response;
        });
        Functions\when('wp_remote_post')->alias(function ($url, $args = []) {
            $this->calls[] = ['method' => 'POST', 'url' => $url, 'args' => $args];
            return $this->response;
        });
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function client(): Client
    {
        return new Client(new Credentials());
    }

    private function respond(int $code, array $body): void
    {
        $this->response = ['code' => $code, 'body' => json_encode($body)];
    }

    public function test_send_posts_payload_with_bearer_and_returns_decoded_202(): void
    {
        $this->respond(202, ['status' => 'accepted', 'channel' => 'whatsapp', 'to' => '5511999999999', 'client_reference' => 'ref-1']);
        $payload = ['to' => '5511999999999', 'client_reference' => 'ref-1'];

        $result = $this->client()->send($payload);

        $this->assertSame('accepted', $result['status']);
        $this->assertSame('ref-1', $result['client_reference']);
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('https://api.example.test/v1/messages', $call['url']);
        $this->assertSame('Bearer sk_test_key', $call['args']['headers']['Authorization']);
        $this->assertSame('application/json', $call['args']['headers']['Content-Type']);
        $this->assertSame('application/json', $call['args']['headers']['Accept']);
        $this->assertSame($payload, json_decode($call['args']['body'], true));
        $this->assertSame(15, $call['args']['timeout']);
    }

    public function test_list_templates_returns_data_array_via_get(): void
    {
        $this->respond(200, ['data' => [['name' => 'welcome']]]);

        $this->assertSame([['name' => 'welcome']], $this->client()->listTemplates());
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('https://api.example.test/v1/templates', $this->calls[0]['url']);
        $this->assertSame('Bearer sk_test_key', $this->calls[0]['args']['headers']['Authorization']);
        $this->assertArrayNotHasKey('body', $this->calls[0]['args']);
    }

    public function test_list_assets_returns_data_array_via_get(): void
    {
        $this->respond(200, ['data' => [['id' => 'a1']]]);

        $this->assertSame([['id' => 'a1']], $this->client()->listAssets());
        $this->assertSame('https://api.example.test/v1/assets', $this->calls[0]['url']);
    }

    public function test_list_returns_empty_array_when_data_missing(): void
    {
        $this->respond(200, []);

        $this->assertSame([], $this->client()->listTemplates());
    }

    public function test_register_webhook_sends_body_and_returns_id_and_secret(): void
    {
        $this->respond(201, ['id' => 'wh_1', 'signing_secret' => 's3cret', 'url' => 'https://site.test/hook']);

        $result = $this->client()->registerWebhook('https://site.test/hook', 's3cret', ['message.status']);

        $this->assertSame('wh_1', $result['id']);
        $this->assertSame('s3cret', $result['signing_secret']);
        $call = $this->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('https://api.example.test/v1/webhook-endpoints', $call['url']);
        $this->assertSame(
            ['url' => 'https://site.test/hook', 'event_types' => ['message.status'], 'signing_secret' => 's3cret'],
            json_decode($call['args']['body'], true)
        );
    }

    /** @return array<string, array{0: int, 1: array, 2: string, 3: ?string}> */
    public static function errorProvider(): array
    {
        return [
            '401 auth'            => [401, ['code' => 'unauthorized', 'message' => 'bad key'], 'auth', 'unauthorized'],
            '402 suspended'       => [402, ['code' => 'service_suspended', 'message' => 'Suspended'], 'billing', 'service_suspended'],
            '402 deactivated'     => [402, ['code' => 'service_deactivated', 'message' => 'Off'], 'billing', 'service_deactivated'],
            '422 client ref'      => [422, ['code' => 'invalid_client_reference', 'message' => 'Too long'], 'validation', 'invalid_client_reference'],
            '404 other 4xx'       => [404, ['code' => 'not_found', 'message' => 'Nope'], 'validation', 'not_found'],
            '500 transient'       => [500, ['code' => 'boom', 'message' => 'Oops'], 'transient', 'boom'],
            '503 transient'       => [503, [], 'transient', null],
        ];
    }

    #[DataProvider('errorProvider')]
    public function test_http_errors_map_to_kind_and_preserve_code(int $status, array $body, string $kind, ?string $code): void
    {
        $this->respond($status, $body);

        try {
            $this->client()->send(['to' => 'x']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame($kind, $e->getKind());
            $this->assertSame($code, $e->getApiCode());
            $this->assertSame($status, $e->getStatus());
            if (isset($body['message'])) {
                $this->assertSame($body['message'], $e->getMessage());
            }
        }
    }

    public function test_wp_error_is_transient(): void
    {
        $err           = new \stdClass();
        $err->is_error = true;
        $this->response = $err;

        try {
            $this->client()->listTemplates();
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame('transient', $e->getKind());
        }
    }

    public function test_non_json_error_body_still_maps_by_status(): void
    {
        $this->response = ['code' => 502, 'body' => '<html>bad gateway</html>'];

        try {
            $this->client()->send([]);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame('transient', $e->getKind());
            $this->assertNull($e->getApiCode());
        }
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function unconfiguredProvider(): array
    {
        return [
            'empty key'      => [['lidmo_api_key' => '']],
            'missing key'    => [['lidmo_api_key' => null]],
            'empty base url' => [['lidmo_api_base_url' => '']],
        ];
    }

    #[DataProvider('unconfiguredProvider')]
    public function test_unconfigured_throws_config_without_http_call(array $override): void
    {
        $this->options = array_merge($this->options, $override);
        if (null === $this->options['lidmo_api_key']) {
            unset($this->options['lidmo_api_key']);
        }

        foreach (['listTemplates', 'listAssets'] as $method) {
            try {
                $this->client()->$method();
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame('config', $e->getKind());
            }
        }
        try {
            $this->client()->send(['to' => 'x']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame('config', $e->getKind());
        }

        $this->assertSame([], $this->calls);
    }

    public function test_api_key_never_appears_in_exception_message(): void
    {
        $this->respond(401, ['code' => 'unauthorized', 'message' => 'bad key']);

        try {
            $this->client()->send([]);
        } catch (ApiException $e) {
            $this->assertStringNotContainsString('sk_test_key', $e->getMessage());
        }
    }
}
