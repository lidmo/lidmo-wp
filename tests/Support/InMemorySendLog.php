<?php

declare(strict_types=1);

namespace Lidmo\Tests\Support;

use Lidmo\Persistence\SendLogStore;

/** Mirrors SendLogRepository semantics (unique ref, terminal states stick). */
final class InMemorySendLog implements SendLogStore
{
    /** @var array<string, array<string, mixed>> */
    public $rows = [];
    /** @var int */
    public $insertCalls = 0;

    public function insertPending(array $row): bool
    {
        $this->insertCalls++;
        $ref = (string) $row['client_reference'];
        if (isset($this->rows[$ref])) {
            return false;
        }
        $row['state']    = 'invalid' === ($row['state'] ?? null) ? 'invalid' : 'pending';
        $row['attempts'] = 0;
        $this->rows[$ref] = $row;

        return true;
    }

    public function findByClientReference(string $ref): ?array
    {
        return $this->rows[$ref] ?? null;
    }

    public function advanceState(string $ref, string $state, array $extra = []): void
    {
        if (!isset($this->rows[$ref]) || in_array($this->rows[$ref]['state'], ['invalid', 'failed'], true)) {
            return;
        }
        if ('accepted' === $state || 'failed' === $state || 'invalid' === $state) {
            $this->rows[$ref]['payload'] = null;
        }
        $this->rows[$ref] = array_merge($this->rows[$ref], array_filter($extra, static function ($v) {
            return null !== $v;
        }), ['state' => $state]);
    }

    public function claim(string $ref): bool
    {
        if (!isset($this->rows[$ref]) || 'pending' !== $this->rows[$ref]['state']) {
            return false;
        }
        $this->rows[$ref]['state'] = 'sending';

        return true;
    }

    public function release(string $ref): void
    {
        if (isset($this->rows[$ref]) && 'sending' === $this->rows[$ref]['state']) {
            $this->rows[$ref]['state'] = 'pending';
        }
    }

    public function bumpAttempts(string $ref): int
    {
        return ++$this->rows[$ref]['attempts'];
    }

    /** @return array<int, array<string, mixed>> */
    public function byState(string $state): array
    {
        return array_values(array_filter($this->rows, static function ($r) use ($state) {
            return $r['state'] === $state;
        }));
    }
}
