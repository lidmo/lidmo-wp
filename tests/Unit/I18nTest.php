<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Lidmo\Plugin;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class I18nTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    private function reset(): void
    {
        (new ReflectionProperty(Plugin::class, 'booted'))->setValue(null, false);
    }

    public function test_trigger_labels_are_english_source_strings_routed_through_gettext(): void
    {
        Monkey\Functions\when('__')->alias(static function ($text) {
            return '[t]' . $text;
        });

        $trigger = new \Lidmo\Triggers\UserRegisterTrigger();

        $this->assertSame('[t]New user registered', $trigger->label());
        $this->assertSame('[t]Name', $trigger->variables()['user.display_name']);
        $this->assertSame('[t]Phone in user profile', $trigger->phoneSources()['user_meta']['label']);
    }
}
