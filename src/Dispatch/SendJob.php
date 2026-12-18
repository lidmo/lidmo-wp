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
    public const MAX_ATTEMPTS = 3;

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

        try {
            $resp = $this->client->send($payload);
        } catch (ApiException $e) {
            $this->handleFailure($clientReference, $e);
            return;
        }

        $extra = [];
        $id    = $resp['id'] ?? ($resp['message_id'] ?? null);
        if (is_scalar($id) && '' !== (string) $id) {
            $extra['provider_message_id'] = (string) $id;
        }
        $this->log->advanceState($clientReference, 'accepted', $extra);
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

        $n = $this->log->bumpAttempts($ref);
        if ($n < self::MAX_ATTEMPTS) {
            $this->queue->enqueueDelayed($ref, self::BACKOFF[$n - 1] ?? 1800);
            return;
        }

        $this->log->advanceState($ref, 'failed', ['error_title' => 'transient retries exhausted']);
    }
}
