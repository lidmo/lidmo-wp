<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Settings\Credentials;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CredentialsTest extends TestCase
{
    /** @var array<string, mixed> */
    private $options = [];

    /** @var array<string, array{0: mixed, 1: mixed}> name => [value, autoload] */
    private $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->options = [];
        $this->writes  = [];

        Functions\when('get_option')->alias(function ($name, $default = false) {
            return array_key_exists($name, $this->options) ? $this->options[$name] : $default;
        });
        Functions\when('update_option')->alias(function ($name, $value, $autoload = null) {
            $this->options[$name] = $value;
            $this->writes[$name]  = [$value, $autoload];
            return true;
        });
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_api_key_is_null_when_nothing_configured(): void
    {
        $this->assertNull((new Credentials())->getApiKey());
    }

    public function test_api_key_falls_back_to_option_without_constant(): void
    {
        $this->options['lidmo_api_key'] = 'opt_key_1234';

        $this->assertSame('opt_key_1234', (new Credentials())->getApiKey());
    }

    public function test_empty_option_is_treated_as_unset(): void
    {
        $this->options['lidmo_api_key'] = '';

        $this->assertNull((new Credentials())->getApiKey());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_api_key_constant_wins_over_option(): void
    {
        define('LIDMO_API_KEY', 'const_key_9999');
        $this->options['lidmo_api_key'] = 'opt_key_1234';

        $this->assertSame('const_key_9999', (new Credentials())->getApiKey());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_empty_constant_does_not_shadow_option(): void
    {
        define('LIDMO_API_KEY', '');
        $this->options['lidmo_api_key'] = 'opt_key_1234';

        $this->assertSame('opt_key_1234', (new Credentials())->getApiKey());
    }

    public function test_set_api_key_persists_with_autoload_off(): void
    {
        (new Credentials())->setApiKey('lidmo_sk_abcdef1234');

        $this->assertSame('lidmo_sk_abcdef1234', $this->options['lidmo_api_key']);
        $this->assertFalse($this->writes['lidmo_api_key'][1]);
        $this->assertSame('lidmo_sk_abcdef1234', (new Credentials())->getApiKey());
    }

    public function test_webhook_secret_is_generated_once_and_stable(): void
    {
        $creds = new Credentials();

        $first  = $creds->getWebhookSecret();
        $second = $creds->getWebhookSecret();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, $second);
        $this->assertSame($first, $this->options['lidmo_webhook_secret']);
        $this->assertFalse($this->writes['lidmo_webhook_secret'][1]);
    }

    public function test_webhook_secret_reuses_existing_option(): void
    {
        $this->options['lidmo_webhook_secret'] = 'existing_secret';

        $this->assertSame('existing_secret', (new Credentials())->getWebhookSecret());
        $this->assertArrayNotHasKey('lidmo_webhook_secret', $this->writes);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_webhook_secret_constant_wins_and_is_not_persisted(): void
    {
        define('LIDMO_WEBHOOK_SECRET', 'const_secret');
        $this->options['lidmo_webhook_secret'] = 'opt_secret';

        $this->assertSame('const_secret', (new Credentials())->getWebhookSecret());
        $this->assertArrayNotHasKey('lidmo_webhook_secret', $this->writes);
    }

    public function test_regenerate_replaces_and_persists_new_secret(): void
    {
        $creds = new Credentials();
        $old   = $creds->getWebhookSecret();

        $new = $creds->regenerateWebhookSecret();

        $this->assertNotSame($old, $new);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $new);
        $this->assertSame($new, $creds->getWebhookSecret());
        $this->assertFalse($this->writes['lidmo_webhook_secret'][1]);
    }

    public function test_mask_reveals_only_last_four(): void
    {
        $masked = (new Credentials())->mask('lidmo_sk_abcdef1234');

        $this->assertStringEndsWith('1234', $masked);
        $this->assertStringNotContainsString('lidmo_sk', $masked);
        $this->assertStringNotContainsString('abcdef', $masked);
        $this->assertSame('••••1234', $masked);
    }

    public function test_mask_hides_short_secrets_entirely(): void
    {
        $this->assertSame('••••', (new Credentials())->mask('abc'));
        $this->assertSame('••••', (new Credentials())->mask(''));
    }

    public function test_api_base_url_defaults_to_production(): void
    {
        $this->assertSame('https://api-bsp.lidmo.app', (new Credentials())->apiBaseUrl());
    }

    public function test_api_base_url_uses_option_and_trims_trailing_slash(): void
    {
        $this->options['lidmo_api_base_url'] = 'https://api.example.test/';

        $this->assertSame('https://api.example.test', (new Credentials())->apiBaseUrl());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_api_base_url_constant_wins(): void
    {
        define('LIDMO_API_BASE_URL', 'https://const.example.test//');
        $this->options['lidmo_api_base_url'] = 'https://opt.example.test';

        $this->assertSame('https://const.example.test', (new Credentials())->apiBaseUrl());
    }
}
