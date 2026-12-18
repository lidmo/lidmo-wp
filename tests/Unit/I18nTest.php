<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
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
        (new ReflectionProperty(Plugin::class, 'pluginFile'))->setValue(null, '');
    }

    public function test_boot_hooks_textdomain_loading_on_init(): void
    {
        Functions\when('register_activation_hook')->justReturn(null);
        Monkey\Actions\expectAdded('init')->once();

        Plugin::boot('/path/to/lidmo.php');

        $this->addToAssertionCount(1);
    }

    public function test_load_textdomain_uses_lidmo_domain_and_languages_dir(): void
    {
        Functions\when('register_activation_hook')->justReturn(null);
        Functions\when('plugin_basename')->justReturn('lidmo/lidmo.php');
        Functions\expect('load_plugin_textdomain')
            ->once()
            ->with('lidmo', false, 'lidmo/languages');

        Plugin::boot('/path/to/lidmo.php');
        Plugin::loadTextdomain();

        $this->addToAssertionCount(1);
    }

    public function test_trigger_labels_are_english_source_strings_routed_through_gettext(): void
    {
        Functions\when('__')->alias(static function ($text) {
            return '[t]' . $text;
        });

        $trigger = new \Lidmo\Triggers\UserRegisterTrigger();

        $this->assertSame('[t]New user registered', $trigger->label());
        $this->assertSame('[t]Name', $trigger->variables()['user.display_name']);
        $this->assertSame('[t]Phone in user profile', $trigger->phoneSources()['user_meta']['label']);
    }
}
