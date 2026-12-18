<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

/**
 * Admin-configured escape hatch: listens to any action hook and exposes its
 * positional args as arg.0..n.
 */
final class CustomHookTrigger implements TriggerInterface
{
    /** @var string */
    private $id;
    /** @var string */
    private $hook;
    /** @var int */
    private $argCount;
    /** @var array<int, string> */
    private $labels;

    /** @param array<string, mixed> $config id, hook, arg_count, labels */
    public function __construct(array $config)
    {
        $this->hook = trim((string) ($config['hook'] ?? ''));
        $this->id = (string) ($config['id'] ?? '');
        $this->argCount = max(0, (int) ($config['arg_count'] ?? 0));
        $labels = isset($config['labels']) && is_array($config['labels']) ? $config['labels'] : [];
        $this->labels = [];
        foreach ($labels as $i => $label) {
            $this->labels[(int) $i] = (string) $label;
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        /* translators: %s: the WordPress action hook name this trigger listens to. */
        return sprintf(__('Custom hook: %s', 'lidmo'), $this->hook);
    }

    public function hook(): string
    {
        return $this->hook;
    }

    public function argCount(): int
    {
        return $this->argCount;
    }

    public function isAvailable(): bool
    {
        return '' !== $this->hook && '' !== $this->id;
    }

    public function variables(): array
    {
        $vars = [];
        for ($i = 0; $i < $this->argCount; $i++) {
            /* translators: %d: the positional index (0-based) of the hook argument. */
            $vars['arg.' . $i] = $this->labels[$i] ?? sprintf(__('Argument %d', 'lidmo'), $i);
        }
        return $vars;
    }

    public function phoneSources(): array
    {
        return [
            'arg' => ['label' => __('Hook argument', 'lidmo'), 'needs' => 'index'],
            'fixed' => ['label' => __('Fixed number', 'lidmo'), 'needs' => 'number'],
        ];
    }

    public function extract(array $hookArgs): array
    {
        $variables = [];
        $args = [];
        $hookArgs = array_values($hookArgs);
        $limit = min(count($hookArgs), $this->argCount);
        for ($i = 0; $i < $limit; $i++) {
            $s = self::stringify($hookArgs[$i]);
            $variables['arg.' . $i] = $s;
            $args[$i] = $s;
        }

        // args act as the per-occurrence discriminator for dedup.
        return ['variables' => $variables, 'context' => ['args' => $args]];
    }

    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string
    {
        if ('fixed' === $sourceId) {
            $n = (string) ($sourceConfig['number'] ?? '');
            return '' !== $n ? $n : null;
        }
        if ('arg' === $sourceId) {
            if (!isset($sourceConfig['index']) || !is_numeric($sourceConfig['index'])) {
                return null;
            }
            $args = $context['args'] ?? [];
            $v = is_array($args) ? ($args[(int) $sourceConfig['index']] ?? null) : null;
            return is_string($v) && '' !== $v ? $v : null;
        }
        return null;
    }

    /** @param mixed $value */
    private static function stringify($value): string
    {
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $j = function_exists('wp_json_encode') ? wp_json_encode($value) : json_encode($value);
            return is_string($j) ? $j : '';
        }
        if (is_object($value)) {
            $class = get_class($value);
            $id = null;
            if (method_exists($value, 'get_id')) {
                $id = $value->get_id();
            } elseif (isset($value->ID)) {
                $id = $value->ID;
            } elseif (isset($value->id)) {
                $id = $value->id;
            }
            return is_scalar($id) && '' !== (string) $id ? $class . '#' . $id : $class;
        }
        return '';
    }
}
