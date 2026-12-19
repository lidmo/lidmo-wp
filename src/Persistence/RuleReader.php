<?php

declare(strict_types=1);

namespace Lidmo\Persistence;

interface RuleReader
{
    /** @return array<int, array<string, mixed>> */
    public function activeForTrigger(string $triggerId): array;
}
