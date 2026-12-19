<?php

declare(strict_types=1);

namespace Lidmo\Tests\Support;

use Lidmo\Dispatch\Queue\QueueInterface;

final class FakeQueue implements QueueInterface
{
    /** @var string[] */
    public $enqueued = [];
    /** @var array<int, array{0: string, 1: int}> */
    public $delayed = [];

    public function enqueue(string $clientReference): void
    {
        $this->enqueued[] = $clientReference;
    }

    public function enqueueDelayed(string $clientReference, int $delaySeconds): void
    {
        $this->delayed[] = [$clientReference, $delaySeconds];
    }
}
