<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Triggers\TriggerInterface;
use Lidmo\Triggers\TriggerRegistry;
use PHPUnit\Framework\TestCase;

final class FakeTrigger implements TriggerInterface
{
    /** @var string */
    private $id;
    /** @var bool */
    private $available;

    public function __construct(string $id, bool $available)
    {
        $this->id = $id;
        $this->available = $available;
    }

    public function id(): string { return $this->id; }
    public function label(): string { return 'Fake ' . $this->id; }
    public function hook(): string { return 'fake_hook'; }
    public function argCount(): int { return 1; }
    public function isAvailable(): bool { return $this->available; }
    public function variables(): array { return []; }
    public function phoneSources(): array { return []; }
    public function extract(array $hookArgs): array { return ['variables' => [], 'context' => []]; }
    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string { return null; }
}

final class TriggerRegistryTest extends TestCase
{
    public function testAvailableReturnsOnlyAvailableTriggers(): void
    {
        $registry = new TriggerRegistry();
        $on = new FakeTrigger('on', true);
        $registry->register($on);
        $registry->register(new FakeTrigger('off', false));

        $available = $registry->available();

        $this->assertCount(1, $available);
        $this->assertSame($on, array_values($available)[0]);
    }

    public function testGetReturnsTriggerByIdOrNull(): void
    {
        $registry = new TriggerRegistry();
        $off = new FakeTrigger('off', false);
        $registry->register($off);

        $this->assertSame($off, $registry->get('off'));
        $this->assertNull($registry->get('missing'));
    }
}
