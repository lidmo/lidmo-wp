<?php

declare(strict_types=1);

namespace Lidmo\Messaging;

/**
 * Reads template definitions from the transient populated by the templates
 * screen. Never touches the network: the hook path must stay fast.
 */
final class CachedTemplateProvider implements TemplateProvider
{
    public const TRANSIENT = 'lidmo_templates';

    public function find(string $name): ?array
    {
        $all = get_transient(self::TRANSIENT);
        if (!is_array($all)) {
            return null;
        }
        $def = $all[$name] ?? null;

        return is_array($def) ? $def : null;
    }
}
