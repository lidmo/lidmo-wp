<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Messaging\PhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneNormalizerTest extends TestCase
{
    /**
     * Decision: no 9th digit is ever invented; numbers keep the digits they came with.
     *
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function cases(): array
    {
        return [
            'formatted mobile'            => ['(11) 98765-4321', '5511987654321'],
            'national mobile'             => ['11987654321', '5511987654321'],
            'already with country code'   => ['5511987654321', '5511987654321'],
            'plus and spaces'             => ['+55 11 98765-4321', '5511987654321'],
            'landline 10 digits'          => ['11 3456-7890', '551134567890'],
            'landline with country code'  => ['551134567890', '551134567890'],
            'trunk zero'                  => ['011 98765-4321', '5511987654321'],
            'trunk zero landline'         => ['0 11 3456-7890', '551134567890'],
            'old 8-digit mobile kept'     => ['11 8765-4321', '551187654321'],
            'no ddd (9 digits)'           => ['987654321', null],
            'empty'                       => ['', null],
            'letters only'                => ['abc', null],
            'too short'                   => ['123', null],
            'too long'                    => ['551198765432100', null],
            'country code but too short'  => ['551198765', null],
            'ddd 55 is a national number' => ['55 98765-4321', '5555987654321'],
            'other country code'          => ['+1 415 555 0100', null],
            'ddd starting with zero'      => ['00 98765-4321', null],
        ];
    }

    #[DataProvider('cases')]
    public function test_to_digits(string $raw, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNormalizer::toDigits($raw));
    }
}
