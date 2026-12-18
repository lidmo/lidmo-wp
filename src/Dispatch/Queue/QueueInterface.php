<?php

declare(strict_types=1);

namespace Lidmo\Dispatch\Queue;

interface QueueInterface
{
    public const HOOK = 'lidmo_send';

    public function enqueue(string $clientReference): void;

    public function enqueueDelayed(string $clientReference, int $delaySeconds): void;
}
