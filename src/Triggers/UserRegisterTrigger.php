<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

final class UserRegisterTrigger implements TriggerInterface
{
    public function id(): string
    {
        return 'user_register';
    }

    public function label(): string
    {
        return __('New user registered', 'lidmo');
    }

    public function hook(): string
    {
        return 'user_register';
    }

    public function argCount(): int
    {
        return 1;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function variables(): array
    {
        return [
            'user.display_name' => __('Name', 'lidmo'),
            'user.email' => __('Email', 'lidmo'),
            'user.login' => __('Login', 'lidmo'),
        ];
    }

    public function phoneSources(): array
    {
        return [
            'fixed' => ['label' => __('Fixed number', 'lidmo'), 'needs' => 'number'],
            'user_meta' => ['label' => __('Phone in user profile', 'lidmo'), 'needs' => 'meta_key'],
        ];
    }

    public function extract(array $hookArgs): array
    {
        $userId = isset($hookArgs[0]) ? (int) $hookArgs[0] : 0;
        $user = $userId > 0 ? get_userdata($userId) : false;

        $variables = [];
        if (is_object($user)) {
            $variables = [
                'user.display_name' => (string) $user->display_name,
                'user.email' => (string) $user->user_email,
                'user.login' => (string) $user->user_login,
            ];
        }

        return ['variables' => $variables, 'context' => ['user_id' => $userId]];
    }

    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string
    {
        if ('fixed' === $sourceId) {
            $n = (string) ($sourceConfig['number'] ?? '');
            return '' !== $n ? $n : null;
        }
        if ('user_meta' === $sourceId) {
            $key = (string) ($sourceConfig['meta_key'] ?? '');
            $userId = (int) ($context['user_id'] ?? 0);
            if ('' === $key || $userId <= 0) {
                return null;
            }
            $v = get_user_meta($userId, $key, true);
            return is_scalar($v) && '' !== (string) $v ? (string) $v : null;
        }
        return null;
    }
}
