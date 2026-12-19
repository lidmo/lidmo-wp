<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

final class WooOrderStatusChangedTrigger implements TriggerInterface
{
    /** @var callable|null */
    private $detector;

    public function __construct(?callable $detector = null)
    {
        $this->detector = $detector;
    }

    public function id(): string
    {
        return 'woo_order_status_changed';
    }

    public function label(): string
    {
        return __('WooCommerce: order status changed', 'lidmo');
    }

    public function hook(): string
    {
        return 'woocommerce_order_status_changed';
    }

    public function argCount(): int
    {
        return 4;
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
            'status.old' => __('Previous status', 'lidmo'),
            'status.new' => __('New status', 'lidmo'),
            'billing.first_name' => __('First name (billing)', 'lidmo'),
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
        $old = WooOrderSupport::str($hookArgs[1] ?? '');
        $new = WooOrderSupport::str($hookArgs[2] ?? '');
        $order = isset($hookArgs[3]) && is_object($hookArgs[3]) ? $hookArgs[3] : WooOrderSupport::order($orderId);

        $variables = [];
        if (null !== $order) {
            $variables = [
                'order.number' => WooOrderSupport::call($order, 'get_order_number'),
                'order.total' => WooOrderSupport::call($order, 'get_total'),
                'status.old' => $old,
                'status.new' => $new,
                'billing.first_name' => WooOrderSupport::call($order, 'get_billing_first_name'),
            ];
        }

        // new_status is the per-occurrence discriminator: the dedup
        // client_reference hashes the context, so each transition of the same
        // order must differ or later transitions would be dropped.
        // changed_at (order modified time) distinguishes repeat transitions
        // (completed -> refunded -> completed) yet is stable if the same hook
        // fires twice for one save.
        $changedAt = '';
        if (null !== $order && method_exists($order, 'get_date_modified')) {
            $dt = $order->get_date_modified();
            if (is_object($dt) && method_exists($dt, 'getTimestamp')) {
                $changedAt = (string) $dt->getTimestamp();
            }
        }

        return [
            'variables' => $variables,
            'context' => ['order_id' => $orderId, 'new_status' => $new, 'old_status' => $old, 'changed_at' => $changedAt],
        ];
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
