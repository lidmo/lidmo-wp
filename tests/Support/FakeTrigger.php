<?php

declare(strict_types=1);

namespace Lidmo\Tests\Support;

use Lidmo\Triggers\TriggerInterface;

final class FakeTrigger implements TriggerInterface
{
    /** @var string */
    private $id;
    /** @var bool */
    private $available;
    /** @var array<string, string> */
    private $variables;
    /** @var array<string, mixed> */
    private $context;
    /** @var string|null */
    private $phone;

    /**
     * @param array<string, string> $variables
     * @param array<string, mixed>  $context
     */
    public function __construct(string $id, bool $available = true, array $variables = [], array $context = [], ?string $phone = null)
    {
        $this->id        = $id;
        $this->available = $available;
        $this->variables = $variables;
        $this->context   = $context;
        $this->phone     = $phone;
    }

    public function id(): string { return $this->id; }
    public function label(): string { return 'Fake ' . $this->id; }
    public function hook(): string { return 'fake_hook'; }
    public function argCount(): int { return 1; }
    public function isAvailable(): bool { return $this->available; }
    public function variables(): array { return []; }
    public function phoneSources(): array { return []; }
    public function extract(array $hookArgs): array { return ['variables' => $this->variables, 'context' => $this->context]; }
    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string { return $this->phone; }
}
