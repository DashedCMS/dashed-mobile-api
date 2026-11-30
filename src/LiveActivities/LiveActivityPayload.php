<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\LiveActivities;

/**
 * Builds APNs liveactivity payloads. Pure, so it can be tested on its own.
 */
final class LiveActivityPayload
{
    /** Seconds until the system marks the activity as outdated. */
    public const STALE_AFTER = 900;

    /** Seconds an ended activity stays on the lock screen. */
    public const DISMISS_AFTER = 300;

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $state
     * @param array<string, mixed> $alert
     * @return array<string, mixed>
     */
    public static function start(string $attributesType, array $attributes, array $state, array $alert, int $now): array
    {
        return ['aps' => [
            'timestamp' => $now,
            'event' => 'start',
            'content-state' => (object) $state,
            'attributes-type' => $attributesType,
            'attributes' => (object) $attributes,
            'alert' => self::alert($alert),
            'stale-date' => $now + self::STALE_AFTER,
        ]];
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $alert
     * @return array<string, mixed>
     */
    public static function update(array $state, ?array $alert, int $now): array
    {
        $aps = [
            'timestamp' => $now,
            'event' => 'update',
            'content-state' => (object) $state,
        ];

        if ($alert !== null) {
            $aps['alert'] = self::alert($alert);
        }

        $aps['stale-date'] = $now + self::STALE_AFTER;

        return ['aps' => $aps];
    }

    /**
     * iOS needs a decodable content-state on every end push. Without a known
     * state, the empty 'productie' state from the shared contract is sent.
     *
     * @param array<string, mixed>|null $state Final state shown until dismissal.
     * @return array<string, mixed>
     */
    public static function end(?array $state, int $now): array
    {
        return ['aps' => [
            'timestamp' => $now,
            'event' => 'end',
            'content-state' => (object) ($state ?? self::emptyState($now)),
            'dismissal-date' => $now + self::DISMISS_AFTER,
        ]];
    }

    /**
     * Minimal valid content-state (all keys of the 'productie' contract).
     *
     * @return array<string, mixed>
     */
    public static function emptyState(int $now): array
    {
        return [
            'printen' => 0,
            'klaar' => 0,
            'storing' => 0,
            'eersteKlaarOm' => null,
            'eersteKlaarPrinter' => null,
            'omzetVandaag' => '',
            'bestellingenVandaag' => 0,
            'teVerzenden' => 0,
            'melding' => null,
            'bijgewerkt' => $now,
        ];
    }

    /** Priority 10 (immediate) with an alert, otherwise 5 (power-friendly). */
    public static function priority(?array $alert): int
    {
        return $alert !== null ? 10 : 5;
    }

    /**
     * Hash of the state without the 'bijgewerkt' timestamp, to see whether
     * anything visible changed.
     *
     * @param array<string, mixed> $state
     */
    public static function stateHash(array $state): string
    {
        unset($state['bijgewerkt']);
        ksort($state);

        return sha1((string) json_encode($state));
    }

    /**
     * @param array<string, mixed> $alert
     * @return array<string, string>
     */
    private static function alert(array $alert): array
    {
        $out = [
            'title' => (string) ($alert['title'] ?? ''),
            'body' => (string) ($alert['body'] ?? ''),
        ];

        if (isset($alert['sound']) && is_string($alert['sound'])) {
            $out['sound'] = $alert['sound'];
        }

        return $out;
    }
}
