<?php

declare(strict_types=1);

namespace Lidmo;

use Lidmo\Admin\ConnectionPage;
use Lidmo\Admin\RulesPage;
use Lidmo\Admin\SendLogPage;
use Lidmo\Api\Client;
use Lidmo\Dispatch\Dispatcher;
use Lidmo\Dispatch\Queue\QueueFactory;
use Lidmo\Dispatch\Queue\QueueInterface;
use Lidmo\Dispatch\SendJob;
use Lidmo\Messaging\CachedTemplateProvider;
use Lidmo\Persistence\RulesRepository;
use Lidmo\Persistence\SendLogRepository;
use Lidmo\Settings\Credentials;
use Lidmo\Support\MigrationRegistry;
use Lidmo\Triggers\Cf7MailSentTrigger;
use Lidmo\Triggers\CustomHookTrigger;
use Lidmo\Triggers\TriggerRegistry;
use Lidmo\Triggers\UserRegisterTrigger;
use Lidmo\Triggers\WooNewOrderTrigger;
use Lidmo\Triggers\WooOrderStatusChangedTrigger;
use Lidmo\Webhook\SignatureVerifier;
use Lidmo\Webhook\WebhookController;

final class Plugin
{
    /** @var bool */
    private static $booted = false;

    /** @var string Absolute path of the main plugin file. */
    private static $pluginFile = '';

    /**
     * Wires the plugin into WordPress. Safe to call more than once.
     */
    public static function boot(string $pluginFile): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted     = true;
        self::$pluginFile = $pluginFile;

        register_activation_hook($pluginFile, [self::class, 'activate']);
        add_action('init', [self::class, 'loadTextdomain']);
        add_action('plugins_loaded', [new self(), 'register']);
    }

    /**
     * Loads the plugin translations (languages/lidmo-<locale>.mo).
     */
    public static function loadTextdomain(): void
    {
        load_plugin_textdomain('lidmo', false, dirname(plugin_basename(self::$pluginFile)) . '/languages');
    }

    /**
     * Activation callback: brings the schema up to date.
     */
    public static function activate(): void
    {
        MigrationRegistry::build()->migrate();
    }

    /**
     * Registers runtime hooks.
     */
    public function register(): void
    {
        $this->upgradeSchemaIfNeeded();

        $registry = new TriggerRegistry();
        $registry->register(new UserRegisterTrigger());
        $registry->register(new WooNewOrderTrigger());
        $registry->register(new WooOrderStatusChangedTrigger());
        $registry->register(new Cf7MailSentTrigger());
        // Admin escape hatch: configs stored by a (future) settings UI.
        $custom = get_option('lidmo_custom_hooks', []);
        foreach (is_array($custom) ? $custom : [] as $config) {
            if (is_array($config)) {
                $trigger = new CustomHookTrigger($config);
                if ($trigger->isAvailable()) {
                    $registry->register($trigger);
                }
            }
        }

        $rules    = new RulesRepository();
        $log      = new SendLogRepository();
        $queue    = QueueFactory::make();
        $client   = new Client(new Credentials());
        $dispatch = new Dispatcher($registry, $rules, $log, new CachedTemplateProvider(), $queue);
        $job      = new SendJob($log, $client, $queue);

        // Background callback for both Action Scheduler and WP-Cron.
        add_action(QueueInterface::HOOK, [$job, 'run'], 10, 1);

        $webhook = new WebhookController(new Credentials(), $log, new SignatureVerifier());
        add_action('rest_api_init', [$webhook, 'registerRoutes']);

        if (is_admin()) {
            (new ConnectionPage(new Credentials(), $client))->register();
            (new RulesPage($registry, $rules, $client))->register();
            (new SendLogPage($log))->register();
        }

        $this->registerTriggerHooks($registry, $rules, $dispatch);
    }

    private function registerTriggerHooks(TriggerRegistry $registry, RulesRepository $rules, Dispatcher $dispatch): void
    {
        $seen = [];
        foreach ($rules->all() as $rule) {
            $triggerId = (string) ($rule['trigger_id'] ?? '');
            if (empty($rule['active']) || isset($seen[$triggerId])) {
                continue;
            }
            $trigger = $registry->get($triggerId);
            if (null === $trigger || !$trigger->isAvailable()) {
                continue;
            }
            $seen[$triggerId] = true;

            add_action(
                $trigger->hook(),
                static function (...$args) use ($dispatch, $triggerId): void {
                    $dispatch->handle($triggerId, $args);
                },
                10,
                $trigger->argCount()
            );
        }
    }

    /**
     * Plugin updates do not fire the activation hook, so bring the schema up
     * to date whenever the stored version is behind.
     */
    private function upgradeSchemaIfNeeded(): void
    {
        $versions = MigrationRegistry::versions();
        if ((int) get_option('lidmo_schema_version', 0) < (int) end($versions)) {
            MigrationRegistry::build()->migrate();
        }
    }
}
