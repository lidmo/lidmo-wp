<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Plugin;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class PluginBootstrapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->resetBooted();
    }

    protected function tearDown(): void
    {
        $this->resetBooted();
        Monkey\tearDown();
        parent::tearDown();
    }

    private function resetBooted(): void
    {
        $prop = new ReflectionProperty(Plugin::class, 'booted');
        $prop->setValue(null, false);
    }

    public function test_boot_registers_activation_hook_and_plugins_loaded(): void
    {
        Functions\expect('register_activation_hook')
            ->once()
            ->with('/path/to/lidmo.php', \Mockery::type('callable'));

        Monkey\Actions\expectAdded('plugins_loaded')->once();

        Plugin::boot('/path/to/lidmo.php');

        $this->addToAssertionCount(1);
    }

    public function test_boot_is_idempotent(): void
    {
        Functions\expect('register_activation_hook')->once();
        Monkey\Actions\expectAdded('plugins_loaded')->once();

        Plugin::boot('/path/to/lidmo.php');
        Plugin::boot('/path/to/lidmo.php');

        $this->addToAssertionCount(1);
    }
}
