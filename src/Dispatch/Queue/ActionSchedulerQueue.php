<?php

declare(strict_types=1);

namespace Lidmo\Dispatch\Queue;

final class ActionSchedulerQueue implements QueueInterface
{
    private const GROUP = 'lidmo';

    public function enqueue(string $clientReference): void
    {
        as_enqueue_async_action(self::HOOK, [$clientReference], self::GROUP);
    }

    public function enqueueDelayed(string $clientReference, int $delaySeconds): void
    {
        as_schedule_single_action(time() + max(0, $delaySeconds), self::HOOK, [$clientReference], self::GROUP);
    }
}
