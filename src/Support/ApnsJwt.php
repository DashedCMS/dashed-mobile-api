<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Support;

use RuntimeException;

/**
 * APNs provider token: a JWT signed with ES256 using the .p8 key from the Apple
 * developer account. Pure (no framework), so it can be tested on its own.
 */
final class ApnsJwt
{
    /**
     * @param string $keyPem Contents of the .p8 file (PEM, EC P-256 private key).
     */
    public static function make(string $keyPem, string $keyId, string $teamId, int $issuedAt): string
    {
        $header = self::base64Url((string) json_encode(['alg' => 'ES256', 'kid' => $keyId]));
        $claims = self::base64Url((string) json_encode(['iss' => $teamId, 'iat' => $issuedAt]));
        $input = $header . '.' . $claims;

        $key = openssl_pkey_get_private($keyPem);
        if ($key === false) {
            throw new RuntimeException('APNs key could not be read.');
        }

        $der = '';
        if (! openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('APNs token could not be signed.');
        }

        return $input . '.' . self::base64Url(self::derToRaw($der));
    }

    /**
     * openssl returns an ECDSA signature as an ASN.1 DER SEQUENCE of two
     * INTEGERs; JWS (ES256) wants the raw R|S concatenation, 32 bytes each.
     */
    public static function derToRaw(string $der, int $partLength = 32): string
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new RuntimeException('Invalid ECDSA signature.');
        }

        // Sequence length (short or long form).
        $length = ord($der[$offset++]);
        if ($length & 0x80) {
            $offset += $length & 0x7F;
        }

        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset++]) !== 0x02) {
                throw new RuntimeException('Invalid ECDSA signature.');
            }
            $intLength = ord($der[$offset++]);
            $int = substr($der, $offset, $intLength);
            $offset += $intLength;

            // Strip the sign byte(s) and left-pad to the fixed length.
            $int = ltrim($int, "\x00");
            $parts[] = str_pad($int, $partLength, "\x00", STR_PAD_LEFT);
        }

        return $parts[0] . $parts[1];
    }

    public static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
