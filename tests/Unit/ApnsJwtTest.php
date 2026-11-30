<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Dashed\DashedMobileApi\Support\ApnsJwt;

/** Plain PHPUnit: no framework needed. A throwaway key is generated per run. */
class ApnsJwtTest extends TestCase
{
    public function test_token_has_es256_header_and_team_claims(): void
    {
        [$private] = self::keyPair();

        $jwt = ApnsJwt::make($private, 'ABC123DEFG', '94WKTNHDJB', 1_700_000_000);
        $parts = explode('.', $jwt);

        $this->assertCount(3, $parts);
        $this->assertSame(['alg' => 'ES256', 'kid' => 'ABC123DEFG'], json_decode(self::decode($parts[0]), true));
        $this->assertSame(['iss' => '94WKTNHDJB', 'iat' => 1_700_000_000], json_decode(self::decode($parts[1]), true));
        $this->assertSame(64, strlen(self::decode($parts[2])));
        $this->assertStringNotContainsString('=', $jwt);
    }

    public function test_signature_verifies_with_the_public_key(): void
    {
        [$private, $public] = self::keyPair();

        // Several runs: a DER integer with a leading sign byte or a short
        // integer must still give a valid raw signature.
        for ($i = 0; $i < 20; $i++) {
            $jwt = ApnsJwt::make($private, 'KEY', 'TEAM', 1_700_000_000 + $i);
            [$header, $claims, $signature] = explode('.', $jwt);

            $der = self::rawToDer(self::decode($signature));
            $this->assertSame(1, openssl_verify($header . '.' . $claims, $der, $public, OPENSSL_ALGO_SHA256));
        }
    }

    public function test_der_to_raw_pads_short_integers_and_strips_sign_bytes(): void
    {
        $r = "\x00" . str_repeat("\xFF", 32); // 33 bytes with sign byte
        $s = str_repeat("\x01", 31);          // 31 bytes, needs padding
        $der = "\x30" . chr(2 + 33 + 2 + 31) . "\x02\x21" . $r . "\x02\x1F" . $s;

        $raw = ApnsJwt::derToRaw($der);

        $this->assertSame(64, strlen($raw));
        $this->assertSame(str_repeat("\xFF", 32), substr($raw, 0, 32));
        $this->assertSame("\x00" . str_repeat("\x01", 31), substr($raw, 32));
    }

    /** @return array{0: string, 1: string} */
    private static function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $private);

        return [$private, openssl_pkey_get_details($key)['key']];
    }

    private static function decode(string $part): string
    {
        return (string) base64_decode(strtr($part, '-_', '+/') . str_repeat('=', (4 - strlen($part) % 4) % 4));
    }

    private static function rawToDer(string $raw): string
    {
        $int = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '' || ord($bytes[0]) & 0x80) {
                $bytes = "\x00" . $bytes;
            }

            return "\x02" . chr(strlen($bytes)) . $bytes;
        };
        $body = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));

        return "\x30" . chr(strlen($body)) . $body;
    }
}
