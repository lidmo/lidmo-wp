<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

interface TriggerInterface
{
    public function id(): string;

    public function label(): string;

    /** WP action hook name. */
    public function hook(): string;

    /** Number of args the hook passes. */
    public function argCount(): int;

    /** Whether the source plugin exists. */
    public function isAvailable(): bool;

    /** @return array<string, string> varKey => human label */
    public function variables(): array;

    /** @return array<string, array<string, string>> sourceId => descriptor */
    public function phoneSources(): array;

    /**
     * @param array<int, mixed> $hookArgs
     * @return array{variables: array<string, string>, context: array<string, mixed>}
     */
    public function extract(array $hookArgs): array;

    /**
     * Returns the raw (non-normalized) phone for the chosen source, or null.
     *
     * @param array<string, mixed> $sourceConfig
     * @param array<string, mixed> $context
     */
    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string;
}
