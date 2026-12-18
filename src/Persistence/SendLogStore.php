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

    public function bumpAttempts(string $ref): int;
}
