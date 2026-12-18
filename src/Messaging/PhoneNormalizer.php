<?php

declare(strict_types=1);

namespace Lidmo\Messaging;

/**
 * Normalizes Brazilian phone numbers to the digits the backend expects in `to`:
 * country code included, no leading "+" (e.g. 5511987654321).
 *
 * It never invents a digit (no 9th-digit insertion): numbers keep the digits they came with.
 */
final class PhoneNormalizer
{
    private const COUNTRY_CODE = '55';

    public static function toDigits(string $raw): ?string
    {
        $raw = trim($raw);
        $hasPlus = strpos($raw, '+') === 0;
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === null || $digits === '') {
            return null;
        }

        // Trunk prefix before the DDD.
        if ($digits[0] === '0') {
            $digits = substr($digits, 1);
        }

        $length = strlen($digits);

        if (($length === 12 || $length === 13) && strpos($digits, self::COUNTRY_CODE) === 0) {
            $full = $digits;
        } elseif (($length === 10 || $length === 11) && !($hasPlus && strpos($digits, self::COUNTRY_CODE) !== 0)) {
            $full = self::COUNTRY_CODE . $digits;
        } else {
            return null;
        }

        // DDD (area code) cannot start with 0.
        if ($full[2] === '0') {
            return null;
        }

        return $full;
    }
}
