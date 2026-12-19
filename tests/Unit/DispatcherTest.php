<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Dispatch\Dispatcher;
use Lidmo\Messaging\TemplateProvider;
use Lidmo\Persistence\RuleReader;
use Lidmo\Tests\Support\FakeQueue;
use Lidmo\Tests\Support\FakeTrigger;
use Lidmo\Tests\Support\InMemorySendLog;
use Lidmo\Triggers\TriggerRegistry;
use PHPUnit\Framework\TestCase;

final class DispatcherTest extends TestCase
{
    /** @var InMemorySendLog */
    private $log;
    /** @var FakeQueue */
    private $queue;
    /** @var array<string, array<string, mixed>> */
    private $templates;
    /** @var array<int, array<string, mixed>> */
    private $rules;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('wp_json_encode')->alias('json_encode');
        $this->log   = new InMemorySendLog();
        $this->queue = new FakeQueue();
        $this->templates = ['welcome' => [
            'name' => 'welcome',
            'language' => 'pt_BR',
            'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}!']],
        ]];
        $this->rules = [[
            'id' => 3,
            'trigger_id' => 'user_register',
            'template_name' => 'welcome',
            'template_language' => 'pt_BR',
            'recipient_source' => ['source' => 'fixed', 'config' => []],
            'bindings' => ['body.1' => ['kind' => 'var', 'value' => 'user.display_name']],
            'sender_external_id' => 'sender-1',
            'active' => true,
        ]];
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function dispatcher(?string $phone = '(11) 91234-4321'): Dispatcher
    {
        $registry = new TriggerRegistry();
        $registry->register(new FakeTrigger('user_register', true, ['user.display_name' => 'Ana'], ['user_id' => 9], $phone));
        $rules = new class($this->rules) implements RuleReader {
            /** @var array<int, array<string, mixed>> */
            private $rules;
            public function __construct(array $rules) { $this->rules = $rules; }
            public function activeForTrigger(string $triggerId): array { return $this->rules; }
        };
        $templates = new class($this->templates) implements TemplateProvider {
            /** @var array<string, array<string, mixed>> */
            private $t;
            public function __construct(array $t) { $this->t = $t; }
            public function find(string $name): ?array { return $this->t[$name] ?? null; }
        };

        return new Dispatcher($registry, $rules, $this->log, $templates, $this->queue);
    }

    public function test_valid_event_inserts_one_pending_row_and_enqueues_once(): void
    {
        $this->dispatcher()->handle('user_register', [9]);

        $pending = $this->log->byState('pending');
        $this->assertCount(1, $pending);
        $this->assertCount(1, $this->queue->enqueued);
        $row = $pending[0];
        $this->assertSame($row['client_reference'], $this->queue->enqueued[0]);
        $this->assertSame('••••4321', $row['recipient_masked']);
        $this->assertStringStartsWith('lidmo-wp:rule_3:evt_', $row['client_reference']);

        $payload = json_decode($row['payload'], true);
        $this->assertSame('whatsapp', $payload['channel']);
        $this->assertSame('5511912344321', $payload['to']);
        $this->assertSame('sender-1', $payload['from']);
        $this->assertSame($row['client_reference'], $payload['client_reference']);
        $this->assertSame('Ana', $payload['template']['components'][0]['parameters'][0]['text']);
        $this->assertStringNotContainsString('5511912344321', (string) json_encode($row['recipient_masked']));
    }

    public function test_same_event_again_does_not_enqueue_a_second_time(): void
    {
        $d = $this->dispatcher();
        $d->handle('user_register', [9]);
        $d->handle('user_register', [9]);

        $this->assertSame(2, $this->log->insertCalls);
        $this->assertCount(1, $this->log->rows);
        $this->assertCount(1, $this->queue->enqueued);
    }

    public function test_from_is_omitted_when_rule_has_no_sender(): void
    {
        $this->rules[0]['sender_external_id'] = '';
        $this->dispatcher()->handle('user_register', [9]);

        $payload = json_decode($this->log->byState('pending')[0]['payload'], true);
        $this->assertArrayNotHasKey('from', $payload);
    }

    public function test_unnormalizable_phone_logs_invalid_and_does_not_enqueue(): void
    {
        $this->dispatcher('abc')->handle('user_register', [9]);

        $this->assertCount(0, $this->log->byState('pending'));
        $invalid = $this->log->byState('invalid');
        $this->assertCount(1, $invalid);
        $this->assertSame('invalid phone number', $invalid[0]['error_title']);
        $this->assertSame([], $this->queue->enqueued);
    }

    public function test_null_phone_logs_invalid(): void
    {
        $this->dispatcher(null)->handle('user_register', [9]);

        $this->assertCount(1, $this->log->byState('invalid'));
        $this->assertSame([], $this->queue->enqueued);
    }

    public function test_template_validation_mismatch_logs_invalid(): void
    {
        $this->rules[0]['bindings'] = []; // body expects 1 parameter, 0 given
        $this->dispatcher()->handle('user_register', [9]);

        $invalid = $this->log->byState('invalid');
        $this->assertCount(1, $invalid);
        $this->assertStringContainsString('Body expects 1', $invalid[0]['error_title']);
        $this->assertSame([], $this->queue->enqueued);
    }

    public function test_template_missing_from_provider_logs_invalid(): void
    {
        $this->templates = [];
        $this->dispatcher()->handle('user_register', [9]);

        $invalid = $this->log->byState('invalid');
        $this->assertCount(1, $invalid);
        $this->assertSame('template unavailable', $invalid[0]['error_title']);
        $this->assertSame([], $this->queue->enqueued);
    }

    public function test_literal_binding_and_missing_variable_become_strings(): void
    {
        $this->templates['welcome']['components'][0]['text'] = '{{1}} {{2}}';
        $this->rules[0]['bindings'] = [
            'body.2' => ['kind' => 'var', 'value' => 'does.not.exist'],
            'body.1' => ['kind' => 'literal', 'value' => 42],
        ];
        $this->dispatcher()->handle('user_register', [9]);

        $params = json_decode($this->log->byState('pending')[0]['payload'], true)['template']['components'][0]['parameters'];
        $this->assertSame('42', $params[0]['text']);
        $this->assertSame('', $params[1]['text']);
    }

    public function test_unknown_trigger_is_a_noop(): void
    {
        $this->dispatcher()->handle('nope', []);

        $this->assertSame([], $this->log->rows);
        $this->assertSame([], $this->queue->enqueued);
    }
}
