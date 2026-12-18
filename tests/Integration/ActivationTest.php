<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Plugin;
use WP_UnitTestCase;

final class ActivationTest extends WP_UnitTestCase
{
    public function test_activation_runs_migration_and_stores_schema_version(): void
    {
        delete_option('lidmo_schema_version');

        Plugin::activate();

        $this->assertNotFalse(get_option('lidmo_schema_version'));
        $this->assertSame(1, (int) get_option('lidmo_schema_version'));
    }
}
