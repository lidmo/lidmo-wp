<?php

declare(strict_types=1);

namespace Lidmo\Dispatch;

use Lidmo\Dispatch\Queue\QueueInterface;
use Lidmo\Messaging\PhoneNormalizer;
use Lidmo\Messaging\TemplateMessageBuilder;
use Lidmo\Messaging\TemplateProvider;
use Lidmo\Messaging\ValidationException;
use Lidmo\Persistence\RuleReader;
use Lidmo\Persistence\SendLogStore;
use Lidmo\Triggers\TriggerRegistry;

/**
 * Synchronous half of the send path. Resolves and validates everything, writes
 * the send-log row (with the final payload) and enqueues the job. Never calls
 * the external API, so the WordPress request is never blocked.
 *
 * Rule binding layout (rule['bindings'], keyed by template slot):
 *   body.N    N-th (1-based) body placeholder
 *   header    the header text parameter, or the media link for media headers
 *   button.N  N-th (0-based) button parameter
 * Each binding is ['kind' => 'var'|'literal', 'value' => string].
 */
final class Dispatcher
{
    private const REF_MAX = 191; // column width of lidmo_send_log.client_reference

    /** @var TriggerRegistry */
    private $registry;
    /** @var RuleReader */
    private $rules;
    /** @var SendLogStore */
    private $log;
    /** @var TemplateProvider */
    private $templates;
    /** @var QueueInterface */
    private $queue;

    public function __construct(
        TriggerRegistry $registry,
        RuleReader $rules,
        SendLogStore $log,
        TemplateProvider $templates,
        QueueInterface $queue
    ) {
        $this->registry  = $registry;
        $this->rules     = $rules;
        $this->log       = $log;
        $this->templates = $templates;
        $this->queue     = $queue;
    }

    /**
     * @param array<int, mixed> $hookArgs
     */
    public function handle(string $triggerId, array $hookArgs): void
    {
        $trigger = $this->registry->get($triggerId);
        if (null === $trigger) {
            return;
        }

        $ctx       = $trigger->extract($hookArgs);
        $variables = (array) ($ctx['variables'] ?? []);
        $context   = (array) ($ctx['context'] ?? []);
        $eventHash = sha1($triggerId . '|' . wp_json_encode($context));

        foreach ($this->rules->activeForTrigger($triggerId) as $rule) {
            $ruleId = (int) ($rule['id'] ?? 0);
            $base   = [
                'rule_id'            => $ruleId,
                'trigger_id'         => $triggerId,
                'sender_external_id' => (string) ($rule['sender_external_id'] ?? ''),
                'template_name'      => (string) ($rule['template_name'] ?? ''),
            ];

            $def = $this->templates->find((string) ($rule['template_name'] ?? ''));
            if (null === $def) {
                $this->logInvalid($base, $eventHash, 'template unavailable', '');
                continue;
            }

            try {
                $built = TemplateMessageBuilder::build(
                    $def,
                    $this->resolveValues((array) ($rule['bindings'] ?? []), $variables, $def)
                );
            } catch (ValidationException $e) {
                $this->logInvalid($base, $eventHash, $e->getMessage(), '');
                continue;
            }

            $source = (array) ($rule['recipient_source'] ?? []);
            $raw    = $trigger->resolvePhone(
                (string) ($source['source'] ?? ''),
                (array) ($source['config'] ?? []),
                $context
            );
            $to = PhoneNormalizer::toDigits((string) $raw);
            if (null === $to) {
                $this->logInvalid($base, $eventHash, 'invalid phone number', '');
                continue;
            }

            $ref     = substr('lidmo-wp:rule_' . $ruleId . ':evt_' . $eventHash, 0, self::REF_MAX);
            $payload = [
                'channel'          => 'whatsapp',
                'to'               => $to,
                'client_reference' => $ref,
                'type'             => 'template',
                'template'         => $built,
            ];
            if ('' !== $base['sender_external_id']) {
                $payload['from'] = $base['sender_external_id'];
            }

            $inserted = $this->log->insertPending($base + [
                'client_reference' => $ref,
                'recipient_masked' => self::mask($to),
                'state'            => 'pending',
                'payload'          => wp_json_encode($payload),
            ]);
            if ($inserted) {
                $this->queue->enqueue($ref);
            }
        }
    }

    public static function mask(string $digits): string
    {
        return '••••' . substr($digits, -4);
    }

    /**
     * @param array<string, mixed> $base
     */
    private function logInvalid(array $base, string $eventHash, string $reason, string $masked): void
    {
        $ref = substr(
            'lidmo-wp:rule_' . $base['rule_id'] . ':inv_' . sha1($eventHash . '|' . $reason),
            0,
            self::REF_MAX
        );
        $this->log->insertPending($base + [
            'client_reference' => $ref,
            'recipient_masked' => $masked,
            'state'            => 'invalid',
            'error_title'      => substr($reason, 0, 255),
        ]);
    }

    /**
     * @param array<string, mixed> $bindings
     * @param array<string, mixed> $variables
     * @param array<string, mixed> $def
     * @return array<string, mixed>
     */
    private function resolveValues(array $bindings, array $variables, array $def): array
    {
        $body    = [];
        $header  = null;
        $buttons = [];

        foreach ($bindings as $slot => $binding) {
            $value = $this->resolveBinding(is_array($binding) ? $binding : [], $variables);
            $slot  = (string) $slot;

            if (1 === preg_match('/^body\.(\d+)$/', $slot, $m)) {
                $body[(int) $m[1]] = $value;
            } elseif ('header' === $slot) {
                $header = $value;
            } elseif (1 === preg_match('/^button\.(\d+)$/', $slot, $m)) {
                $buttons[] = [
                    'index'    => (int) $m[1],
                    'sub_type' => self::buttonSubType($def, (int) $m[1]),
                    'value'    => $value,
                ];
            } else {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message, caught and mapped/escaped before any output.
                throw new ValidationException(sprintf('Unknown binding slot "%s".', $slot));
            }
        }

        ksort($body);
        $values = ['body' => array_values($body), 'buttons' => $buttons];
        if (null !== $header) {
            $values['header'] = self::headerValue($def, $header);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $binding
     * @param array<string, mixed> $variables
     */
    private function resolveBinding(array $binding, array $variables): string
    {
        $value = $binding['value'] ?? '';
        if ('literal' === ($binding['kind'] ?? null)) {
            return is_scalar($value) ? (string) $value : '';
        }
        $v = is_string($value) ? ($variables[$value] ?? '') : '';

        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * @param array<string, mixed> $def
     * @return string|array<string, string>
     */
    private static function headerValue(array $def, string $value)
    {
        foreach ((array) ($def['components'] ?? []) as $c) {
            if (is_array($c) && 'HEADER' === strtoupper((string) ($c['type'] ?? ''))) {
                $format = strtoupper((string) ($c['format'] ?? 'TEXT'));
                if ('TEXT' !== $format) {
                    return ['kind' => strtolower($format), 'link' => $value];
                }
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $def
     */
    private static function buttonSubType(array $def, int $index): string
    {
        foreach ((array) ($def['components'] ?? []) as $c) {
            if (is_array($c) && 'BUTTONS' === strtoupper((string) ($c['type'] ?? ''))) {
                $b = array_values((array) ($c['buttons'] ?? []))[$index] ?? null;

                return is_array($b) && 'QUICK_REPLY' === strtoupper((string) ($b['type'] ?? '')) ? 'quick_reply' : 'url';
            }
        }

        return 'url';
    }
}
