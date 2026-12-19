<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Api\ApiException;
use Lidmo\Api\MessageSender;
use Lidmo\Dispatch\SendJob;
use Lidmo\Tests\Support\FakeQueue;
use Lidmo\Tests\Support\InMemorySendLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SendJobTest extends TestCase
{
    /** @var InMemorySendLog */
    private $log;
    /** @var FakeQueue */
    private $queue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log   = new InMemorySendLog();
        $this->queue = new FakeQueue();
        $this->log->insertPending([
            'client_reference' => 'ref-1',
            'rule_id' => 1,
            'payload' => json_encode(['channel' => 'whatsapp', 'to' => '5511912344321']),
        ]);
    }

    /** @param \Throwable|array<string, mixed> $outcome */
    private function sender($outcome): MessageSender
    {
        return new class($outcome) implements MessageSender {
            /** @var \Throwable|array<string, mixed> */
            private $outcome;
            /** @var int */
            public $calls = 0;
            /** @var array<int, array<string, mixed>> */
            public $payloads = [];
            public function __construct($outcome) { $this->outcome = $outcome; }
            public function send(array $payload): array
            {
                $this->calls++;
                $this->payloads[] = $payload;
                if ($this->outcome instanceof \Throwable) {
                    throw $this->outcome;
                }
                return $this->outcome;
            }
        };
    }

    public function test_success_sends_stored_payload_and_marks_accepted(): void
    {
        $sender = $this->sender(['status' => 'accepted']);
        (new SendJob($this->log, $sender, $this->queue))->run('ref-1');

        $this->assertSame(1, $sender->calls);
        $this->assertSame('5511912344321', $sender->payloads[0]['to']);
        $this->assertSame('accepted', $this->log->rows['ref-1']['state']);
        $this->assertNull($this->log->rows['ref-1']['payload']);
    }

    public function test_non_json_2xx_body_still_marks_accepted(): void
    {
        (new SendJob($this->log, $this->sender([]), $this->queue))->run('ref-1');

        $this->assertSame('accepted', $this->log->rows['ref-1']['state']);
        $this->assertArrayNotHasKey('provider_message_id', $this->log->rows['ref-1']);
    }

    #[DataProvider('terminalKinds')]
    public function test_non_transient_errors_fail_without_retry(string $kind, int $status): void
    {
        $sender = $this->sender(new ApiException($kind, 'service suspended', 'service_suspended', $status));
        (new SendJob($this->log, $sender, $this->queue))->run('ref-1');

        $this->assertSame('failed', $this->log->rows['ref-1']['state']);
        $this->assertSame('service_suspended', $this->log->rows['ref-1']['error_code']);
        $this->assertSame('service suspended', $this->log->rows['ref-1']['error_title']);
        $this->assertSame([], $this->queue->delayed);
        $this->assertSame([], $this->queue->enqueued);
        $this->assertSame(0, $this->log->rows['ref-1']['attempts']);
        $this->assertNull($this->log->rows['ref-1']['payload']);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function terminalKinds(): array
    {
        return [
            'billing' => [ApiException::KIND_BILLING, 402],
            'auth' => [ApiException::KIND_AUTH, 401],
            'validation' => [ApiException::KIND_VALIDATION, 422],
            'config' => [ApiException::KIND_CONFIG, 0],
        ];
    }

    public function test_transient_error_bumps_attempts_and_reschedules_with_backoff(): void
    {
        $sender = $this->sender(new ApiException(ApiException::KIND_TRANSIENT, 'boom', null, 503));
        $job    = new SendJob($this->log, $sender, $this->queue);

        $job->run('ref-1');
        $this->assertSame('pending', $this->log->rows['ref-1']['state']);
        $this->assertSame(1, $this->log->rows['ref-1']['attempts']);
        $this->assertSame([['ref-1', 60]], $this->queue->delayed);

        $job->run('ref-1');
        $this->assertSame(2, $this->log->rows['ref-1']['attempts']);
        $this->assertSame(['ref-1', 300], $this->queue->delayed[1]);
    }

    public function test_transient_failures_use_all_three_backoffs_then_fail(): void
    {
        $sender = $this->sender(new ApiException(ApiException::KIND_TRANSIENT, 'boom', null, 503));
        $job    = new SendJob($this->log, $sender, $this->queue);

        $job->run('ref-1');
        $job->run('ref-1');
        $job->run('ref-1');
        $this->assertSame('pending', $this->log->rows['ref-1']['state']);
        $this->assertSame([['ref-1', 60], ['ref-1', 300], ['ref-1', 1800]], $this->queue->delayed);

        $job->run('ref-1'); // 4th attempt (1 initial + 3 retries)
        $this->assertSame('failed', $this->log->rows['ref-1']['state']);
        $this->assertSame('transient retries exhausted', $this->log->rows['ref-1']['error_title']);
        $this->assertNull($this->log->rows['ref-1']['payload']);
        $this->assertCount(3, $this->queue->delayed);

        $job->run('ref-1'); // never re-sends
        $this->assertSame(4, $sender->calls);
    }

    public function test_non_api_throwable_never_strands_row_in_sending_and_scrubs_on_exhaustion(): void
    {
        $sender = $this->sender(new \RuntimeException('boom'));
        $job    = new SendJob($this->log, $sender, $this->queue);

        $job->run('ref-1');
        $this->assertSame('pending', $this->log->rows['ref-1']['state']);
        $this->assertSame([['ref-1', 60]], $this->queue->delayed);

        $job->run('ref-1');
        $job->run('ref-1');
        $job->run('ref-1');
        $this->assertSame('failed', $this->log->rows['ref-1']['state']);
        $this->assertNull($this->log->rows['ref-1']['payload']);
        $this->assertCount(3, $this->queue->delayed);
    }

    public function test_already_claimed_row_is_not_sent(): void
    {
        $this->log->claim('ref-1'); // another worker got it
        $sender = $this->sender(['status' => 'accepted']);
        (new SendJob($this->log, $sender, $this->queue))->run('ref-1');

        $this->assertSame(0, $sender->calls);
    }

    public function test_row_not_pending_is_never_resent(): void
    {
        $this->log->advanceState('ref-1', 'accepted');
        $sender = $this->sender(['id' => 'x']);
        (new SendJob($this->log, $sender, $this->queue))->run('ref-1');

        $this->assertSame(0, $sender->calls);
        $this->assertSame('accepted', $this->log->rows['ref-1']['state']);
    }

    public function test_unknown_reference_is_a_noop(): void
    {
        $sender = $this->sender(['id' => 'x']);
        (new SendJob($this->log, $sender, $this->queue))->run('missing');

        $this->assertSame(0, $sender->calls);
    }

    public function test_corrupt_payload_fails_without_sending(): void
    {
        $this->log->rows['ref-1']['payload'] = '{not json';
        $sender = $this->sender(['id' => 'x']);
        (new SendJob($this->log, $sender, $this->queue))->run('ref-1');

        $this->assertSame(0, $sender->calls);
        $this->assertSame('failed', $this->log->rows['ref-1']['state']);
    }
}
