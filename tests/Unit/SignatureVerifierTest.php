<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Webhook\SignatureVerifier;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    // Cross-repo parity vector shared with the lidmo-bsp Relay.
    private const SECRET = 'whsec_test_relay';
    private const BODY   = '{"id":"evt_test_001","type":"message.status"}';
    private const TS     = 1735000000;
    private const DIGEST = '1a4ce459486606d12395c6a442cc8023860c93925fc978ba3198edbd93db3476';

    private function header(): string
    {
        return 't=' . self::TS . ',v1=' . self::DIGEST;
    }

    private function verify(string $header, ?int $now = self::TS, string $body = self::BODY, string $secret = self::SECRET): bool
    {
        return (new SignatureVerifier())->verify($body, $header, $secret, $now);
    }

    public function test_digest_matches_the_parity_vector(): void
    {
        $this->assertSame(self::DIGEST, hash_hmac('sha256', self::TS . '.' . self::BODY, self::SECRET));
        $this->assertTrue($this->verify($this->header()));
    }

    public function test_now_defaults_to_the_current_time(): void
    {
        $t = time();
        $h = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . self::BODY, self::SECRET);
        $this->assertTrue($this->verify($h, null));
        $this->assertFalse($this->verify($this->header(), null));
    }

    public function test_timestamp_tolerance_is_300_seconds_both_ways(): void
    {
        $this->assertTrue($this->verify($this->header(), self::TS + 300));
        $this->assertTrue($this->verify($this->header(), self::TS - 300));
        $this->assertFalse($this->verify($this->header(), self::TS + 301));
        $this->assertFalse($this->verify($this->header(), self::TS - 301));
    }

    public function test_tampered_body_timestamp_or_secret_fails(): void
    {
        $this->assertFalse($this->verify($this->header(), self::TS, self::BODY . ' '));
        $this->assertFalse($this->verify('t=' . (self::TS + 1) . ',v1=' . self::DIGEST));
        $this->assertFalse($this->verify($this->header(), self::TS, self::BODY, 'other'));
    }

    public function test_empty_secret_fails_even_with_matching_digest(): void
    {
        $h = 't=' . self::TS . ',v1=' . hash_hmac('sha256', self::TS . '.' . self::BODY, '');
        $this->assertFalse($this->verify($h, self::TS, self::BODY, ''));
    }

    public function test_missing_header_t_or_v1_fails(): void
    {
        $this->assertFalse($this->verify(''));
        $this->assertFalse($this->verify('t=' . self::TS));
        $this->assertFalse($this->verify('v1=' . self::DIGEST));
    }

    public function test_legacy_body_only_signature_is_rejected(): void
    {
        $legacy = hash_hmac('sha256', self::BODY, self::SECRET);
        $this->assertFalse($this->verify('sha256=' . $legacy));
        $this->assertFalse($this->verify('t=' . self::TS . ',v1=' . $legacy));
    }

    public function test_duplicate_t_or_v1_fails(): void
    {
        $this->assertFalse($this->verify('t=' . self::TS . ',' . $this->header()));
        $this->assertFalse($this->verify($this->header() . ',v1=' . self::DIGEST));
    }

    public function test_unknown_keys_and_spaces_are_tolerated(): void
    {
        $this->assertTrue($this->verify($this->header() . ',v2=abc,foo'));
        $this->assertTrue($this->verify(' t = ' . self::TS . ' , v1 = ' . self::DIGEST . ' '));
    }

    public function test_malformed_timestamp_fails(): void
    {
        foreach (['', 'abc', '-1', '1735000000.5', '1e9', '0000001735000000'] as $t) {
            $this->assertFalse($this->verify('t=' . $t . ',v1=' . self::DIGEST), $t);
        }
    }

    public function test_signature_covers_the_raw_t_substring(): void
    {
        $this->assertFalse($this->verify('t=0' . self::TS . ',v1=' . self::DIGEST));

        $raw = hash_hmac('sha256', '0' . self::TS . '.' . self::BODY, self::SECRET);
        $this->assertTrue($this->verify('t=0' . self::TS . ',v1=' . $raw));
    }

    public function test_only_ascii_spaces_are_trimmed(): void
    {
        foreach (["\t", "\n", "\r", "\0", "\x0B"] as $ws) {
            $this->assertFalse($this->verify('t=' . $ws . self::TS . ',v1=' . self::DIGEST), bin2hex($ws));
            $this->assertFalse($this->verify('t=' . self::TS . ',v1=' . self::DIGEST . $ws), bin2hex($ws));
            $this->assertFalse($this->verify($ws . 't=' . self::TS . ',v1=' . self::DIGEST), bin2hex($ws));
        }
    }
}
