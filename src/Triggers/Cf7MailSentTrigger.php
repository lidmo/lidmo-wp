<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

final class Cf7MailSentTrigger implements TriggerInterface
{
    /** @var callable|null */
    private $detector;

    public function __construct(?callable $detector = null)
    {
        $this->detector = $detector;
    }

    public function id(): string
    {
        return 'cf7_mail_sent';
    }

    public function label(): string
    {
        return __('Contact Form 7: form submitted', 'lidmo');
    }

    public function hook(): string
    {
        return 'wpcf7_mail_sent';
    }

    public function argCount(): int
    {
        return 1;
    }

    public function isAvailable(): bool
    {
        if (null !== $this->detector) {
            return (bool) ($this->detector)();
        }
        return class_exists('WPCF7') || defined('WPCF7_VERSION');
    }

    public function variables(): array
    {
        // Common defaults only; extract() passes through every posted field.
        return [
            'form.your-name' => __('Field your-name', 'lidmo'),
            'form.your-email' => __('Field your-email', 'lidmo'),
            'form.your-tel' => __('Field your-tel', 'lidmo'),
        ];
    }

    public function phoneSources(): array
    {
        return [
            'form_field' => ['label' => __('Form field', 'lidmo'), 'needs' => 'field'],
            'fixed' => ['label' => __('Fixed number', 'lidmo'), 'needs' => 'number'],
        ];
    }

    public function extract(array $hookArgs): array
    {
        $form = $hookArgs[0] ?? null;
        $formId = is_object($form) && method_exists($form, 'id') ? $form->id() : null;

        $posted = [];
        $submittedAt = (string) time();
        if (class_exists('WPCF7_Submission')) {
            $submission = \WPCF7_Submission::get_instance();
            if (is_object($submission) && method_exists($submission, 'get_meta')) {
                $ts = $submission->get_meta('timestamp');
                if (is_scalar($ts) && '' !== (string) $ts) {
                    $submittedAt = (string) $ts;
                }
            }
            if (is_object($submission) && method_exists($submission, 'get_posted_data')) {
                $data = $submission->get_posted_data();
                if (is_array($data)) {
                    foreach ($data as $key => $value) {
                        $posted[(string) $key] = self::stringify($value);
                    }
                }
            }
        }

        $variables = [];
        foreach ($posted as $key => $value) {
            $variables['form.' . $key] = $value;
        }

        return ['variables' => $variables, 'context' => ['form_id' => $formId, 'submitted_at' => $submittedAt, 'posted' => $posted]];
    }

    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string
    {
        if ('fixed' === $sourceId) {
            $n = (string) ($sourceConfig['number'] ?? '');
            return '' !== $n ? $n : null;
        }
        if ('form_field' === $sourceId) {
            $field = (string) ($sourceConfig['field'] ?? '');
            $posted = $context['posted'] ?? [];
            if ('' === $field || !is_array($posted) || !isset($posted[$field])) {
                return null;
            }
            $v = $posted[$field];
            return is_scalar($v) && '' !== (string) $v ? (string) $v : null;
        }
        return null;
    }

    /** @param mixed $value */
    private static function stringify($value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map([self::class, 'stringify'], $value));
        }
        return is_scalar($value) ? (string) $value : '';
    }
}
