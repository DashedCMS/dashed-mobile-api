<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Dashed\DashedMobileApi\Models\DeviceToken;

class ExpoPushService
{
    private const ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function __construct(private AbilityResolver $abilities)
    {
    }

    /**
     * Stuur een push naar alle geregistreerde devices van users die `$ability` hebben.
     *
     * @param array<string, mixed> $data
     */
    public function notifyAbility(string $ability, string $title, string $body, array $data = [], string $sound = 'default', ?string $channelId = null, ?string $imageUrl = null, ?string $notificationType = null, ?string $orderOrigin = null, ?string $siteId = null, ?string $categoryId = null, bool $mutableContent = false): void
    {
        $this->notify(DeviceToken::with('user')->get(), $ability, $title, $body, $data, $sound, $channelId, $imageUrl, $notificationType, $orderOrigin, $siteId, $categoryId, $mutableContent);
    }

    /**
     * Stuur een push naar de devices van precies deze gebruikers (id's), met
     * dezelfde filters als notifyAbility(): voorkeur per type, order-origin,
     * stille uren en ingetrokken sessies. Met $ability valt daarbovenop af wie
     * dat app-recht niet heeft.
     *
     * @param array<int, int> $userIds
     * @param array<string, mixed> $data
     */
    public function notifyUsers(array $userIds, string $title, string $body, array $data = [], string $sound = 'default', ?string $channelId = null, ?string $imageUrl = null, ?string $notificationType = null, ?string $orderOrigin = null, ?string $siteId = null, ?string $categoryId = null, ?string $ability = null, bool $mutableContent = false): void
    {
        if ($userIds === []) {
            return;
        }

        $this->notify(DeviceToken::with('user')->whereIn('user_id', $userIds)->get(), $ability, $title, $body, $data, $sound, $channelId, $imageUrl, $notificationType, $orderOrigin, $siteId, $categoryId, $mutableContent);
    }

    /**
     * @param \Illuminate\Support\Collection<int, DeviceToken> $devices
     * @param array<string, mixed> $data
     */
    private function notify($devices, ?string $ability, string $title, string $body, array $data, string $sound, ?string $channelId, ?string $imageUrl, ?string $notificationType, ?string $orderOrigin, ?string $siteId, ?string $categoryId, bool $mutableContent = false): void
    {
        $preferences = $notificationType !== null ? app(NotificationPreferences::class) : null;
        $origins = $orderOrigin !== null ? app(OrderOriginPreferences::class) : null;
        // Stille uren: tijdens het ingestelde venster krijgt de gebruiker geen
        // automatische push. Een zelf-aangevraagde testnotificatie gaat via
        // sendToTokens() en wordt hier dus bewust niet gefilterd.
        $quietHours = app(QuietHours::class);

        $candidates = $devices
            ->filter(fn (DeviceToken $d): bool => $d->user !== null
                && ($ability === null || in_array($ability, $this->abilities->abilitiesFor($d->user), true))
                && ($preferences === null || $preferences->wants($d->user, (string) $notificationType, $siteId))
                && ($origins === null || $origins->wants($d->user, $orderOrigin))
                && ! $quietHours->isQuiet($d->user));

        $tokens = $this->activeTokens($candidates);

        $this->sendToTokens($tokens, $title, $body, $data, $sound, $channelId, $imageUrl, $categoryId, $mutableContent);
    }

    /**
     * Filtert device-tokens waarvan de registrerende Sanctum-sessie is
     * ingetrokken (uitgelogd): rijen met een access_token_id dat niet meer in
     * personal_access_tokens bestaat, vallen af. Rijen zonder koppeling
     * (access_token_id NULL, legacy) blijven werken tot ze opnieuw registreren.
     *
     * @param \Illuminate\Support\Collection<int, DeviceToken> $candidates
     * @return array<int, string>
     */
    private function activeTokens($candidates): array
    {
        $sessionIds = $candidates->pluck('access_token_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values();

        $live = [];
        if ($sessionIds->isNotEmpty()) {
            foreach (DB::table('personal_access_tokens')->whereIn('id', $sessionIds->all())->pluck('id') as $id) {
                $live[(int) $id] = true;
            }
        }

        return $candidates
            ->filter(fn (DeviceToken $d): bool => $d->access_token_id === null || isset($live[(int) $d->access_token_id]))
            ->pluck('token')
            ->all();
    }

    /**
     * @param array<int, string|null> $tokens
     * @param array<string, mixed> $data
     * @param string $sound iOS-geluidsbestand (bv. 'order.wav') of 'default'
     * @param string|null $channelId Android-notificatiekanaal (bepaalt daar het geluid)
     * @param bool $mutableContent iOS: laat de notification service extension van de app de melding aanpassen
     *                             (bv. een foto uit data.image_url laden); Expo zet dan mutable-content: 1
     */
    public function sendToTokens(array $tokens, string $title, string $body, array $data = [], string $sound = 'default', ?string $channelId = null, ?string $imageUrl = null, ?string $categoryId = null, bool $mutableContent = false): void
    {
        $valid = array_values(array_filter(
            $tokens,
            static fn ($t): bool => is_string($t) && str_starts_with($t, 'ExponentPushToken'),
        ));

        if ($valid === []) {
            return;
        }

        $messages = array_map(static function (string $token) use ($title, $body, $data, $sound, $channelId, $imageUrl, $categoryId, $mutableContent): array {
            $message = [
                'to' => $token,
                'title' => $title,
                'body' => $body,
                'sound' => $sound,
                'data' => $data,
            ];
            if ($channelId !== null) {
                $message['channelId'] = $channelId;
            }
            if ($imageUrl !== null) {
                // Toont een afbeelding bij de notificatie (standaard het sitelogo,
                // of wat PushNotification::image() zette). Android direct; iOS via
                // de notification service extension van de app.
                $message['richContent'] = ['image' => $imageUrl];
            }
            if ($mutableContent) {
                $message['mutableContent'] = true;
            }
            if ($categoryId !== null) {
                // De OS-notificatiecategorie die de actie-knoppen aanstuurt
                // (iOS notification category / Android action buttons).
                $message['categoryId'] = $categoryId;
            }

            return $message;
        }, $valid);

        Http::acceptJson()->asJson()->post(self::ENDPOINT, $messages);
    }
}
