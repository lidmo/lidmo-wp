<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

final class TriggerRegistry
{
    /** @var array<string, TriggerInterface> */
    private $triggers = [];

    public function register(TriggerInterface $t): void
    {
        $this->triggers[$t->id()] = $t;
    }

    /** @return array<string, TriggerInterface> */
    public function available(): array
    {
        return array_filter($this->triggers, static function (TriggerInterface $t): bool {
            return $t->isAvailable();
        });
    }

    public function get(string $id): ?TriggerInterface
    {
        return $this->triggers[$id] ?? null;
    }
}
