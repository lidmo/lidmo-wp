<?php

declare(strict_types=1);

namespace Lidmo\Webhook;

/**
 * Verifies the timestamp-bound HMAC-SHA256 signature of a webhook delivery.
 *
 * Header: `X-Lidmo-Signature: t=<unix_seconds>,v1=<hex HMAC of "<t>.<rawBody>">`.
 * There is deliberately no body-only fallback (anti-downgrade).
 */
final class SignatureVerifier
{
    private const TOLERANCE_SECONDS = 300;

    public function verify(string $rawBody, string $signatureHeader, string $secret, ?int $now = null): bool
    {
        if ('' === $secret) {
            return false;
        }

        $fields = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', $part, 2);
            $key  = trim($pair[0]);
            if ('t' !== $key && 'v1' !== $key) {
                continue;
            }
            if (isset($fields[$key])) {
                return false;
            }
            $fields[$key] = trim($pair[1] ?? '');
        }

        if (!isset($fields['t'], $fields['v1']) || 1 !== preg_match('/\A\d{1,12}\z/', $fields['t'])) {
            return false;
        }

        $timestamp = (int) $fields['t'];
        if (abs(($now ?? time()) - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        return hash_equals($expected, $fields['v1']);
    }
}
