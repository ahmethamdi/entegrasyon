<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Identity\Support\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * RFC 6238 Ek B test vektörleri (SHA-1, sır "12345678901234567890").
 * RFC 8 hane verir; 6 haneli kod son altı hanedir.
 */
final class TotpTest extends TestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** @return array<string, array{int, string}> */
    public static function vectors(): array
    {
        return [
            '59' => [59, '287082'],
            '1111111109' => [1111111109, '081804'],
            '1111111111' => [1111111111, '050471'],
            '1234567890' => [1234567890, '005924'],
            '2000000000' => [2000000000, '279037'],
        ];
    }

    #[Test]
    #[DataProvider('vectors')]
    public function it_matches_the_rfc_vectors(int $time, string $expected): void
    {
        $this->assertSame($expected, Totp::code(self::SECRET, Totp::stepAt($time)));
    }

    #[Test]
    public function base32_round_trips(): void
    {
        $this->assertSame(self::SECRET, Totp::base32Encode('12345678901234567890'));
        $this->assertSame('12345678901234567890', Totp::base32Decode(self::SECRET));
    }

    #[Test]
    public function it_accepts_one_step_of_clock_drift_but_not_two(): void
    {
        $now = 1234567890;
        $previous = Totp::code(self::SECRET, Totp::stepAt($now) - 1);
        $tooOld = Totp::code(self::SECRET, Totp::stepAt($now) - 2);

        $this->assertSame(Totp::stepAt($now) - 1, Totp::verify(self::SECRET, $previous, $now));
        $this->assertNull(Totp::verify(self::SECRET, $tooOld, $now));
    }

    #[Test]
    public function it_rejects_malformed_codes(): void
    {
        $this->assertNull(Totp::verify(self::SECRET, '12345', 59));
        $this->assertNull(Totp::verify(self::SECRET, 'abcdef', 59));
        $this->assertSame(Totp::stepAt(59), Totp::verify(self::SECRET, '287 082', 59));
    }

    #[Test]
    public function new_secrets_are_160_bits(): void
    {
        $secret = Totp::generateSecret();

        $this->assertSame(32, strlen($secret));
        $this->assertSame(20, strlen(Totp::base32Decode($secret)));
    }
}
