<?php

declare(strict_types=1);

namespace Lidmo\Support;

final class Migrator
{
    public const OPTION = 'lidmo_schema_version';

    /** @var array<int, callable> version => migration callback */
    private $migrations = [];

    public function add(int $version, callable $sql): void
    {
        $this->migrations[$version] = $sql;
    }

    /**
     * Runs every registered migration newer than the stored version, in
     * ascending order, then stores the highest applied version.
     */
    public function migrate(): void
    {
        $current = (int) get_option(self::OPTION, 0);

        ksort($this->migrations);
        $applied = $current;
        foreach ($this->migrations as $version => $migration) {
            if ($version <= $current) {
                continue;
            }
            $migration();
            $applied = $version;
        }

        if (false === get_option(self::OPTION) || $applied !== $current) {
            update_option(self::OPTION, $applied);
        }
    }
}
