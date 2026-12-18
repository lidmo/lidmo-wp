<?php

declare(strict_types=1);

namespace Lidmo\Dispatch;

use Lidmo\Api\ApiException;
use Lidmo\Api\MessageSender;
use Lidmo\Dispatch\Queue\QueueInterface;
use Lidmo\Persistence\SendLogStore;

/**
 * Background half of the send path: loads the persisted payload and calls the
 * API. Idempotent: only rows still in `pending` are ever sent.
 */
final class SendJob
{
    public const MAX_RETRIES = 3;

    /** Backoff (seconds) after the 1st, 2nd failed attempt: 1m, 5m, 30m. */
    private const BACKOFF = [60, 300, 1800];

    /** @var SendLogStore */
    private $log;
    /** @var MessageSender */
    private $client;
    /** @var QueueInterface */
    private $queue;

    public function __construct(SendLogStore $log, MessageSender $client, QueueInterface $queue)
    {
        $this->log    = $log;
        $this->client = $client;
        $this->queue  = $queue;
    }

    public function run(string $clientReference): void
    {
        $row = $this->log->findByClientReference($clientReference);
        if (null === $row || 'pending' !== ($row['state'] ?? null)) {
            return;
        }

        $payload = isset($row['payload']) && is_string($row['payload']) ? json_decode($row['payload'], true) : null;
        if (!is_array($payload)) {
            $this->log->advanceState($clientReference, 'failed', ['error_title' => 'corrupt payload']);
            return;
        }

        // Atomic claim: only one concurrent worker may reach the HTTP call.
        if (!$this->log->claim($clientReference)) {
            return;
        }

        try {
            $this->client->send($payload);
        } catch (ApiException $e) {
            $this->handleFailure($clientReference, $e);
            return;
        } catch (\Throwable $e) {
            // Never strand the row in `sending`: treat as transient (bounded retries, then failed + scrub).
            $this->retryOrFail($clientReference);
            return;
        }

        $this->log->advanceState($clientReference, 'accepted');
    }

    private function handleFailure(string $ref, ApiException $e): void
    {
        if (ApiException::KIND_TRANSIENT !== $e->getKind()) {
            $this->log->advanceState($ref, 'failed', [
                'error_code'  => $e->getApiCode(),
                'error_title' => substr($e->getMessage(), 0, 255),
            ]);
            return;
        }

        $this->retryOrFail($ref);
    }

    private function retryOrFail(string $ref): void
    {
        // 1 initial attempt + 3 delayed retries (60s, 5m, 30m), then terminal.
        $n = $this->log->bumpAttempts($ref);
        if ($n >= 1 && $n <= self::MAX_RETRIES) {
            $this->log->release($ref);
            $this->queue->enqueueDelayed($ref, self::BACKOFF[$n - 1]);
            return;
        }

        $this->log->advanceState($ref, 'failed', ['error_title' => 'transient retries exhausted']);
    }
}
