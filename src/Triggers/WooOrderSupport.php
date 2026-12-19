<?php

declare(strict_types=1);

namespace Lidmo\Triggers;

/**
 * Shared helpers for the WooCommerce triggers (fatal-safe order access).
 */
final class WooOrderSupport
{
    /** @return object|null */
    public static function order(int $orderId)
    {
        if ($orderId <= 0 || !function_exists('wc_get_order')) {
            return null;
        }
        $order = wc_get_order($orderId);
        return is_object($order) ? $order : null;
    }

    /** @param mixed $value */
    public static function str($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public static function call(object $order, string $getter): string
    {
        return method_exists($order, $getter) ? self::str($order->{$getter}()) : '';
    }

    /** @param array<string, mixed> $context */
    public static function phone(array $context): ?string
    {
        $order = self::order((int) ($context['order_id'] ?? 0));
        if (null === $order) {
            return null;
        }
        $phone = self::call($order, 'get_billing_phone');
        return '' !== $phone ? $phone : null;
    }

    /** @param array<string, mixed> $config */
    public static function fixed(array $config): ?string
    {
        $n = self::str($config['number'] ?? '');
        return '' !== $n ? $n : null;
    }
}
