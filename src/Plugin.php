<?php

declare(strict_types=1);

namespace Lidmo;

use Lidmo\Support\MigrationRegistry;

final class Plugin
{
    /** @var bool */
    private static $booted = false;

    /**
     * Wires the plugin into WordPress. Safe to call more than once.
     */
    public static function boot(string $pluginFile): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        register_activation_hook($pluginFile, [self::class, 'activate']);
        add_action('plugins_loaded', [new self(), 'register']);
    }

    /**
     * Activation callback: brings the schema up to date.
     */
    public static function activate(): void
    {
        MigrationRegistry::build()->migrate();
    }

    /**
     * Registers runtime hooks. Later tasks extend this.
     */
    public function register(): void
    {
    }
}
