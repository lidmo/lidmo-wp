<?php

declare(strict_types=1);

namespace Lidmo\Messaging;

/**
 * Builds the `template` object for POST /v1/messages from a template definition
 * (one entry of GET /v1/templates, Meta component shape) and resolved values.
 *
 * Pure function: no WordPress calls.
 */
final class TemplateMessageBuilder
{
    private const MEDIA_KINDS = ['IMAGE' => 'image', 'VIDEO' => 'video', 'DOCUMENT' => 'document'];

    /**
     * @param array<string, mixed> $templateDef
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public static function build(array $templateDef, array $values): array
    {
        $name = $templateDef['name'] ?? null;
        $language = $templateDef['language'] ?? null;
        if (!is_string($name) || $name === '' || !is_string($language) || $language === '') {
            throw new ValidationException('Template definition is missing name or language.');
        }

        $components = [];
        $seenButtons = false;
        foreach ((array) ($templateDef['components'] ?? []) as $def) {
            $type = is_array($def) && isset($def['type']) && is_string($def['type'])
                ? strtoupper($def['type'])
                : '';

            switch ($type) {
                case 'BODY':
                    $component = self::body($def, $values);
                    break;
                case 'HEADER':
                    $component = self::header($def, $values);
                    break;
                case 'BUTTONS':
                    $seenButtons = true;
                    foreach (self::buttons($def, $values) as $button) {
                        $components[] = $button;
                    }
                    $component = null;
                    break;
                case 'FOOTER':
                    $component = null;
                    break;
                default:
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
                    throw new ValidationException(sprintf('Unknown template component type "%s".', $type));
            }

            if ($component !== null) {
                $components[] = $component;
            }
        }

        if (!$seenButtons && !empty($values['buttons'])) {
            throw new ValidationException('Button values given but the template has no buttons.');
        }

        return ['name' => $name, 'language' => $language, 'components' => $components];
    }

    /** Count of distinct {{n}} placeholders. */
    private static function placeholderCount(string $text): int
    {
        if (preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $text, $m) === 0) {
            return 0;
        }

        return count(array_unique($m[1]));
    }

    /**
     * @param array<string, mixed> $def
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    private static function body(array $def, array $values): ?array
    {
        $expected = self::placeholderCount((string) ($def['text'] ?? ''));
        $given = isset($values['body']) ? (array) $values['body'] : [];
        if (count($given) !== $expected) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
            throw new ValidationException(sprintf('Body expects %d parameter(s), %d given.', $expected, count($given)));
        }
        if ($expected === 0) {
            return null;
        }

        $parameters = [];
        foreach (array_values($given) as $value) {
            if (!is_scalar($value)) {
                throw new ValidationException('Body parameters must be strings.');
            }
            $parameters[] = ['type' => 'text', 'text' => (string) $value];
        }

        return ['type' => 'body', 'parameters' => $parameters];
    }

    /**
     * @param array<string, mixed> $def
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    private static function header(array $def, array $values): ?array
    {
        $format = strtoupper((string) ($def['format'] ?? 'TEXT'));
        $given = $values['header'] ?? null;

        if ($format === 'TEXT') {
            $expected = self::placeholderCount((string) ($def['text'] ?? ''));
            if ($expected === 0) {
                if ($given !== null && $given !== '') {
                    throw new ValidationException('Header value given but the header has no placeholder.');
                }

                return null;
            }
            if ($expected > 1) {
                throw new ValidationException('Text header supports at most one parameter.');
            }
            if (!is_string($given) || $given === '') {
                throw new ValidationException('Header expects 1 text parameter.');
            }

            return ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => $given]]];
        }

        if (!isset(self::MEDIA_KINDS[$format])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
            throw new ValidationException(sprintf('Unsupported header format "%s".', $format));
        }
        $kind = self::MEDIA_KINDS[$format];
        if (!is_array($given) || ($given['kind'] ?? null) !== $kind
            || !isset($given['link']) || !is_string($given['link']) || $given['link'] === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
            throw new ValidationException(sprintf('Header expects a %s with a non-empty link.', $kind));
        }

        return ['type' => 'header', 'parameters' => [['type' => $kind, $kind => ['link' => $given['link']]]]];
    }

    /**
     * @param array<string, mixed> $def
     * @param array<string, mixed> $values
     * @return array<int, array<string, mixed>>
     */
    private static function buttons(array $def, array $values): array
    {
        $given = [];
        foreach ((array) ($values['buttons'] ?? []) as $entry) {
            if (!is_array($entry) || !isset($entry['index'], $entry['sub_type'], $entry['value'])) {
                throw new ValidationException('Malformed button value.');
            }
            $given[(int) $entry['index']] = $entry;
        }

        $out = [];
        foreach (array_values((array) ($def['buttons'] ?? [])) as $index => $button) {
            $type = is_array($button) ? strtoupper((string) ($button['type'] ?? '')) : '';
            $entry = $given[$index] ?? null;
            unset($given[$index]);

            if ($type === 'URL' && self::placeholderCount((string) ($button['url'] ?? '')) > 0) {
                $subType = 'url';
                $param = ['type' => 'text', 'text' => ''];
                $required = true;
            } elseif ($type === 'QUICK_REPLY') {
                $subType = 'quick_reply';
                $param = ['type' => 'payload', 'payload' => ''];
                $required = false;
            } else {
                if ($entry !== null) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
                    throw new ValidationException(sprintf('Button %d is static but a value was given.', $index));
                }
                continue;
            }

            if ($entry === null) {
                if ($required) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
                    throw new ValidationException(sprintf('Button %d requires a value.', $index));
                }
                continue;
            }
            if ($entry['sub_type'] !== $subType || !is_scalar($entry['value']) || (string) $entry['value'] === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message in a pure (no-WordPress) builder, caught and escaped before any output.
                throw new ValidationException(sprintf('Button %d expects a non-empty "%s" value.', $index, $subType));
            }

            $key = $subType === 'url' ? 'text' : 'payload';
            $param[$key] = (string) $entry['value'];
            $out[] = [
                'type' => 'button',
                'sub_type' => $subType,
                'index' => (string) $index,
                'parameters' => [$param],
            ];
        }

        if ($given !== []) {
            throw new ValidationException('Button value given for a button that does not exist.');
        }

        return $out;
    }
}
