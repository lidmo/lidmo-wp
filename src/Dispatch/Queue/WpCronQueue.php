<?php

declare(strict_types=1);

namespace Lidmo\Dispatch\Queue;

final class WpCronQueue implements QueueInterface
{
    public function enqueue(string $clientReference): void
    {
        wp_schedule_single_event(time(), self::HOOK, [$clientReference]);
    }

    public function enqueueDelayed(string $clientReference, int $delaySeconds): void
    {
        wp_schedule_single_event(time() + max(0, $delaySeconds), self::HOOK, [$clientReference]);
    }
}
