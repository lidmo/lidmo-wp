<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Tests\Support\FakeTrigger;
use Lidmo\Triggers\TriggerRegistry;
use PHPUnit\Framework\TestCase;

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
