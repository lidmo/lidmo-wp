<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Webhook\SignatureVerifier;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    private const SECRET = 'test-secret';
    private const BODY   = '{"id":"evt_1","type":"message.status"}';

    private function sign(string $body, string $secret = self::SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    public function test_valid_signature_and_fresh_timestamp_passes(): void
    {
        $v = new SignatureVerifier();
        $this->assertTrue($v->verify(self::BODY, $this->sign(self::BODY), (string) time(), self::SECRET));
    }

    public function test_matches_precomputed_hmac(): void
    {
        $sig = 'sha256=342e519ce0ad6c03a36b98eeb3f1d130db4813b9df4d1160eda488d712dc78ee';
        $this->assertTrue((new SignatureVerifier())->verify('abc', $sig, (string) time(), 'k'));
    }

    public function test_tampered_body_fails(): void
    {
        $v = new SignatureVerifier();
        $this->assertFalse($v->verify(self::BODY . ' ', $this->sign(self::BODY), (string) time(), self::SECRET));
    }

    public function test_wrong_secret_fails(): void
    {
        $v = new SignatureVerifier();
        $this->assertFalse($v->verify(self::BODY, $this->sign(self::BODY, 'other'), (string) time(), self::SECRET));
    }

    public function test_missing_or_wrong_prefix_fails(): void
    {
        $v   = new SignatureVerifier();
        $hex = hash_hmac('sha256', self::BODY, self::SECRET);
        $this->assertFalse($v->verify(self::BODY, $hex, (string) time(), self::SECRET));
        $this->assertFalse($v->verify(self::BODY, 'sha1=' . $hex, (string) time(), self::SECRET));
        $this->assertFalse($v->verify(self::BODY, '', (string) time(), self::SECRET));
    }

    public function test_stale_or_future_timestamp_fails(): void
    {
        $v = new SignatureVerifier();
        $this->assertFalse($v->verify(self::BODY, $this->sign(self::BODY), (string) (time() - 301 - 5), self::SECRET));
        $this->assertFalse($v->verify(self::BODY, $this->sign(self::BODY), (string) (time() + 400), self::SECRET));
        $this->assertTrue($v->verify(self::BODY, $this->sign(self::BODY), (string) (time() - 100), self::SECRET));
    }

    public function test_non_numeric_timestamp_fails(): void
    {
        $v = new SignatureVerifier();
        $this->assertFalse($v->verify(self::BODY, $this->sign(self::BODY), 'abc', self::SECRET));
        $this->assertFalse($v->verify(self::BODY, $this->sign(self::BODY), '', self::SECRET));
    }
}
