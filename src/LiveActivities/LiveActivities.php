<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\LiveActivities;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Dashed\DashedMobileApi\Support\ApnsClient;
use Dashed\DashedMobileApi\Jobs\RefreshLiveActivity;

/**
 * Entry point for server-driven Live Activities.
 *
 *   LiveActivities::register('productie', new ProductieLiveActivity());
 *   LiveActivities::refresh('productie');                                     // progress
 *   LiveActivities::refresh('productie', ['title' => 'Printer klaar', 'body' => 'P2S 2 is klaar']); // lights up
 */
final class LiveActivities
{
    public static function register(string $type, LiveActivityDefinition $definition): void
    {
        app(LiveActivityRegistry::class)->register($type, $definition);
    }

    public static function definition(string $type): ?LiveActivityDefinition
    {
        return app(LiveActivityRegistry::class)->get($type);
    }

    /** @return array<int, string> */
    public static function types(): array
    {
        return app(LiveActivityRegistry::class)->types();
    }

    public static function enabled(): bool
    {
        return ApnsClient::configured();
    }

    /**
     * Queue a refresh of every recipient's activity of this type: start, update
     * or end, whatever fits. With an alert the activity lights up on the lock
     * screen and the alert body becomes the 'melding' line.
     *
     * Without APNs config this does nothing (one info log line per day).
     *
     * @param array{title: string, body: string, sound?: string}|null $alert
     */
    public static function refresh(string $type, ?array $alert = null): void
    {
        if (! self::enabled()) {
            // The scheduler starts a new process every minute: remember the
            // log line in the cache, not in a static.
            if (Cache::add('dashed-mobile-api:live-activities-inert-logged', true, 86400)) {
                Log::info('Live Activities are inactive: no APNs key configured (dashed-mobile-api.apns).');
            }

            return;
        }

        if (self::definition($type) === null) {
            return;
        }

        RefreshLiveActivity::dispatch($type, $alert)->afterCommit();
    }
}
