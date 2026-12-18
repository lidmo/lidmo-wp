<?php

declare(strict_types=1);

namespace Lidmo\Webhook;

/**
 * Verifies the HMAC-SHA256 signature and freshness of a webhook delivery.
 */
final class SignatureVerifier
{
    private const PREFIX = 'sha256=';

    public function verify(
        string $rawBody,
        string $signatureHeader,
        string $timestampHeader,
        string $secret,
        int $toleranceSeconds = 300
    ): bool {
        if (0 !== strpos($signatureHeader, self::PREFIX) || '' === $secret) {
            return false;
        }

        if (1 !== preg_match('/^\d{1,12}$/', $timestampHeader)) {
            return false;
        }
        if (abs(time() - (int) $timestampHeader) > $toleranceSeconds) {
            return false;
        }

        $expected = self::PREFIX . hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signatureHeader);
    }
}
