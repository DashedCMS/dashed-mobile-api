<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Support;

use Throwable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

/**
 * Sends Live Activity pushes straight to APNs (HTTP/2, token-based auth).
 * Expo's push service cannot deliver liveactivity pushes, hence this client.
 *
 * Never logs the key or full tokens.
 */
class ApnsClient
{
    public const HOST_SANDBOX = 'https://api.sandbox.push.apple.com';

    public const HOST_PRODUCTION = 'https://api.push.apple.com';

    /** Apple accepts a provider token for 60 minutes; renew well before. */
    private const JWT_TTL_SECONDS = 50 * 60;

    /** Enabled only with a key id and a readable .p8 key file. */
    public static function configured(): bool
    {
        $keyId = (string) config('dashed-mobile-api.apns.key_id', '');
        $path = (string) config('dashed-mobile-api.apns.key_path', '');

        return $keyId !== '' && $path !== '' && is_file($path) && is_readable($path);
    }

    public static function topic(): string
    {
        return config('dashed-mobile-api.apns.bundle_id', 'nl.dashed.app') . '.push-type.liveactivity';
    }

    /**
     * @param string $environment 'sandbox' or 'production'
     * @param array<string, mixed> $payload
     */
    public function send(string $token, string $environment, array $payload, int $priority): ApnsResult
    {
        if (! self::configured()) {
            return new ApnsResult(0, 'NotConfigured');
        }

        $host = $environment === 'production' ? self::HOST_PRODUCTION : self::HOST_SANDBOX;

        try {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $response = Http::withOptions(['version' => 2.0])
                ->withHeaders([
                    'authorization' => 'bearer ' . $this->providerToken(),
                    'apns-push-type' => 'liveactivity',
                    'apns-topic' => self::topic(),
                    'apns-priority' => (string) $priority,
                ])
                ->timeout(10)
                ->withBody($body, 'application/json')
                ->post($host . '/3/device/' . $token);
        } catch (Throwable $e) {
            // Exception messages contain the request URL, so the full token.
            Log::warning('APNs request failed', ['token' => self::mask($token), 'error' => self::redact($e->getMessage(), $token)]);

            return new ApnsResult(0, 'ConnectionFailed');
        }

        $result = new ApnsResult(
            $response->status(),
            $response->successful() ? null : (string) ($response->json('reason') ?? ''),
            $response->header('apns-id') ?: null,
        );

        if (! $result->ok()) {
            Log::info('APNs rejected a Live Activity push', [
                'status' => $result->status,
                'reason' => $result->reason,
                'token' => self::mask($token),
                'environment' => $environment,
            ]);

            // An expired or invalid provider token: start fresh next time.
            if (in_array($result->reason, ['ExpiredProviderToken', 'InvalidProviderToken'], true)) {
                Cache::forget(self::cacheKey());
            }
        }

        return $result;
    }

    /** Signed provider token, shared across workers and reused up to 50 minutes. */
    public function providerToken(): string
    {
        return Cache::remember(self::cacheKey(), self::JWT_TTL_SECONDS, static fn (): string => ApnsJwt::make(
            (string) file_get_contents((string) config('dashed-mobile-api.apns.key_path')),
            (string) config('dashed-mobile-api.apns.key_id'),
            (string) config('dashed-mobile-api.apns.team_id'),
            time(),
        ));
    }

    /** Last characters only, enough to tell tokens apart in a log. */
    public static function mask(string $token): string
    {
        return '…' . substr($token, -6);
    }

    /** Replace the token (any case) in a message with its masked form. */
    public static function redact(string $message, string $token): string
    {
        return $token === '' ? $message : str_ireplace($token, self::mask($token), $message);
    }

    private static function cacheKey(): string
    {
        return 'dashed-mobile-api:apns-jwt:' . config('dashed-mobile-api.apns.key_id') . ':' . config('dashed-mobile-api.apns.team_id');
    }
}
