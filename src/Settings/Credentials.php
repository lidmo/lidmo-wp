<?php

declare(strict_types=1);

namespace Lidmo\Settings;

/**
 * Stores the API key and the webhook secret.
 *
 * A constant (wp-config.php) always takes precedence over the stored option.
 * Options are written with autoload disabled. Raw secrets are never logged;
 * use mask() whenever a stored value must be shown.
 */
final class Credentials
{
    private const OPTION_API_KEY        = 'lidmo_api_key';
    private const OPTION_WEBHOOK_SECRET = 'lidmo_webhook_secret';
    private const OPTION_API_BASE_URL   = 'lidmo_api_base_url';

    private const CONST_API_KEY        = 'LIDMO_API_KEY';
    private const CONST_WEBHOOK_SECRET = 'LIDMO_WEBHOOK_SECRET';
    private const CONST_API_BASE_URL   = 'LIDMO_API_BASE_URL';

    /**
     * Production API base. Used when neither the LIDMO_API_BASE_URL constant
     * nor the stored option is set. Endpoints ("/v1/...") are appended by the
     * API client, so this base carries no path.
     */
    private const DEFAULT_API_BASE_URL = 'https://api-bsp.lidmo.app';

    public function getApiKey(): ?string
    {
        $value = $this->resolve(self::CONST_API_KEY, self::OPTION_API_KEY);

        return '' === $value ? null : $value;
    }

    public function setApiKey(string $key): void
    {
        update_option(self::OPTION_API_KEY, $key, false);
    }

    public function getWebhookSecret(): string
    {
        $existing = $this->resolve(self::CONST_WEBHOOK_SECRET, self::OPTION_WEBHOOK_SECRET);
        if ('' !== $existing) {
            return $existing;
        }

        return $this->regenerateWebhookSecret();
    }

    public function regenerateWebhookSecret(): string
    {
        $secret = bin2hex(random_bytes(32));
        update_option(self::OPTION_WEBHOOK_SECRET, $secret, false);

        return $secret;
    }

    /**
     * Reveals only the last 4 characters. Secrets shorter than 5 are fully hidden.
     */
    public function mask(string $secret): string
    {
        if (strlen($secret) <= 4) {
            return '••••';
        }

        return '••••' . substr($secret, -4);
    }

    public function apiBaseUrl(): string
    {
        $resolved = $this->resolve(self::CONST_API_BASE_URL, self::OPTION_API_BASE_URL);
        $base     = '' !== $resolved ? $resolved : self::DEFAULT_API_BASE_URL;

        return rtrim($base, '/');
    }

    /**
     * Constant (non-empty) > option > ''.
     */
    private function resolve(string $constant, string $option): string
    {
        if (defined($constant)) {
            $value = constant($constant);
            if (is_string($value) && '' !== $value) {
                return $value;
            }
        }

        $stored = get_option($option, '');

        return is_string($stored) ? $stored : '';
    }
}
