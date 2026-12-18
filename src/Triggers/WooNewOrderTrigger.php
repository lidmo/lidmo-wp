<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

final class WooNewOrderTrigger implements TriggerInterface
{
    /** @var callable|null */
    private $detector;

    public function __construct(?callable $detector = null)
    {
        $this->detector = $detector;
    }

    public function id(): string
    {
        return 'woo_new_order';
    }

    public function label(): string
    {
        return __('WooCommerce: new order', 'lidmo');
    }

    public function hook(): string
    {
        return 'woocommerce_new_order';
    }

    public function argCount(): int
    {
        return 1;
    }

    public function isAvailable(): bool
    {
        return null !== $this->detector ? (bool) ($this->detector)() : class_exists('WooCommerce');
    }

    public function variables(): array
    {
        return [
            'order.number' => __('Order number', 'lidmo'),
            'order.total' => __('Order total', 'lidmo'),
            'order.status' => __('Order status', 'lidmo'),
            'billing.first_name' => __('First name (billing)', 'lidmo'),
            'billing.last_name' => __('Last name (billing)', 'lidmo'),
        ];
    }

    public function phoneSources(): array
    {
        return [
            'order_phone' => ['label' => __('Order billing phone', 'lidmo'), 'needs' => 'none'],
            'fixed' => ['label' => __('Fixed number', 'lidmo'), 'needs' => 'number'],
        ];
    }

    public function extract(array $hookArgs): array
    {
        $orderId = isset($hookArgs[0]) ? (int) $hookArgs[0] : 0;
        $order = WooOrderSupport::order($orderId);

        $variables = [];
        if (null !== $order) {
            $variables = [
                'order.number' => WooOrderSupport::call($order, 'get_order_number'),
                'order.total' => WooOrderSupport::call($order, 'get_total'),
                'order.status' => WooOrderSupport::call($order, 'get_status'),
                'billing.first_name' => WooOrderSupport::call($order, 'get_billing_first_name'),
                'billing.last_name' => WooOrderSupport::call($order, 'get_billing_last_name'),
            ];
        }

        return ['variables' => $variables, 'context' => ['order_id' => $orderId]];
    }

    public function resolvePhone(string $sourceId, array $sourceConfig, array $context): ?string
    {
        if ('fixed' === $sourceId) {
            return WooOrderSupport::fixed($sourceConfig);
        }
        if ('order_phone' === $sourceId) {
            return WooOrderSupport::phone($context);
        }
        return null;
    }
}
