<?php

declare(strict_types=1);

namespace Lidmo\Persistence;

interface SendLogStore
{
    /** @param array<string, mixed> $row */
    public function insertPending(array $row): bool;

    /** @return array<string, mixed>|null */
    public function findByClientReference(string $ref): ?array;

    /** @param array<string, mixed> $extra */
    public function advanceState(string $ref, string $state, array $extra = []): void;

    /** Atomic pending -> sending; true only for the single winner. */
    public function claim(string $ref): bool;

    /** sending -> pending, so a retry can claim again. */
    public function release(string $ref): void;

    public function bumpAttempts(string $ref): int;
}
