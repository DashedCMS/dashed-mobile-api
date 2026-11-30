<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Jobs;

use Throwable;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Dashed\DashedMobileApi\Support\ApnsClient;
use Dashed\DashedMobileApi\Models\LiveActivityToken;
use Dashed\DashedMobileApi\LiveActivities\LiveActivities;
use Dashed\DashedMobileApi\LiveActivities\RefreshPlanner;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Dashed\DashedMobileApi\LiveActivities\LiveActivityPayload;
use Dashed\DashedMobileApi\LiveActivities\LiveActivityDefinition;

/**
 * Brings every recipient's Live Activity of one type up to date: start it
 * (push-to-start), update it, or end it. The rules live in RefreshPlanner.
 */
class RefreshLiveActivity implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Alert used for a start when the refresh itself has none. */
    public const DEFAULT_START_ALERT = ['title' => 'Productie', 'body' => 'Live volgen gestart'];

    /** How long the last alert body stays on the activity as 'melding'. */
    private const MELDING_TTL = 1800;

    public int $tries = 3;

    public int $backoff = 5;

    /** Refreshes without an alert collapse into one per type for 5 seconds. */
    public int $uniqueFor = 5;

    private string $uniqueKey;

    /**
     * @param array{title: string, body: string, sound?: string}|null $alert
     */
    public function __construct(public string $type, public ?array $alert = null)
    {
        // An alert must always go out, so it never collapses into another refresh.
        $this->uniqueKey = $alert === null ? $type : $type . ':' . bin2hex(random_bytes(8));
    }

    public function uniqueId(): string
    {
        return $this->uniqueKey;
    }

    public function handle(ApnsClient $apns): void
    {
        if (! ApnsClient::configured()) {
            return;
        }

        $definition = LiveActivities::definition($this->type);
        if ($definition === null) {
            return;
        }

        // One refresh per type at a time, so an alert and the scheduled
        // refresh never both send a push-to-start.
        Cache::lock('dashed-mobile-api:live-activity-lock:' . $this->type, 60)
            ->block(20, fn () => $this->refresh($apns, $definition));
    }

    private function refresh(ApnsClient $apns, LiveActivityDefinition $definition): void
    {
        // Ended activities are only needed shortly (start confirmation);
        // dismissed ones stay until the state has been empty once.
        LiveActivityToken::where('activity_type', $this->type)
            ->where('kind', LiveActivityToken::KIND_UPDATE)
            ->whereNotNull('ended_at')
            ->whereNull('dismissed_at')
            ->where('ended_at', '<', now()->subDay())
            ->delete();

        $tokensByUser = LiveActivityToken::where('activity_type', $this->type)->get()->groupBy('user_id');
        if ($tokensByUser->isEmpty()) {
            return;
        }

        $recipients = collect($definition->recipients())->keyBy(fn ($user): int => (int) $user->getKey());

        $meldingKey = 'dashed-mobile-api:live-activity-melding:' . $this->type;
        if ($this->alert !== null) {
            Cache::put($meldingKey, (string) ($this->alert['body'] ?? ''), self::MELDING_TTL);
        }
        $melding = $this->alert !== null ? (string) ($this->alert['body'] ?? '') : Cache::get($meldingKey);

        foreach ($tokensByUser as $userId => $tokens) {
            try {
                $user = $recipients->get((int) $userId);
                $state = $user !== null ? $definition->state($user) : null;

                $this->refreshUser($apns, $definition, (int) $userId, $tokens, $state, $melding);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * @param Collection<int, LiveActivityToken> $tokens
     * @param array<string, mixed>|null $state
     */
    private function refreshUser(ApnsClient $apns, LiveActivityDefinition $definition, int $userId, Collection $tokens, ?array $state, ?string $melding): void
    {
        $now = time();

        if ($state !== null) {
            if ($this->alert !== null || (($state['melding'] ?? null) === null && $melding !== null && $melding !== '')) {
                $state['melding'] = $melding;
            }
            $state['bijgewerkt'] ??= $now;
        }

        $snapshot = static fn (LiveActivityToken $t): array => [
            'id' => (int) $t->id,
            'started_at' => $t->started_at?->getTimestamp(),
            'last_pushed_at' => $t->last_pushed_at?->getTimestamp(),
            'last_state_hash' => $t->last_state_hash,
        ];

        $updateTokens = $tokens->where('kind', LiveActivityToken::KIND_UPDATE);

        // Nothing to show: a dismissal has done its job, the next real start
        // may happen again without an alert.
        if ($state === null && $updateTokens->whereNotNull('dismissed_at')->isNotEmpty()) {
            LiveActivityToken::whereIn('id', $updateTokens->whereNotNull('dismissed_at')->pluck('id'))->update(['dismissed_at' => null]);
        }

        $lastUpdateTokenAt = $updateTokens->max(fn (LiveActivityToken $t): ?int => $t->created_at?->getTimestamp());

        $plan = RefreshPlanner::plan(
            $state !== null ? LiveActivityPayload::stateHash($state) : null,
            $this->alert !== null,
            $updateTokens->whereNull('ended_at')->map($snapshot)->values()->all(),
            $tokens->where('kind', LiveActivityToken::KIND_PUSH_TO_START)->map($snapshot)->values()->all(),
            $lastUpdateTokenAt,
            $now,
            $state !== null && $updateTokens->whereNotNull('dismissed_at')->isNotEmpty(),
        );

        $lastStateKey = 'dashed-mobile-api:live-activity-state:' . $this->type . ':' . $userId;
        $byId = $tokens->keyBy('id');

        foreach ($plan as $step) {
            /** @var LiveActivityToken $token */
            $token = $byId->get($step['id']);

            [$payload, $priority] = match ($step['action']) {
                RefreshPlanner::END => [LiveActivityPayload::end(Cache::get($lastStateKey) ?? $state, $now), 5],
                RefreshPlanner::UPDATE => [LiveActivityPayload::update($state, $this->alert, $now), LiveActivityPayload::priority($this->alert)],
                RefreshPlanner::START => [LiveActivityPayload::start(
                    $definition->attributesType(),
                    $definition->attributes(),
                    $state,
                    $this->alert ?? self::DEFAULT_START_ALERT,
                    $now,
                ), 10],
            };

            $result = $apns->send($token->token, $token->environment, $payload, $priority);

            if ($result->tokenInvalid()) {
                // An update token that died while there is still something to
                // show: the user removed the activity. Remember that instead
                // of starting it again on the next refresh.
                if ($step['action'] === RefreshPlanner::UPDATE) {
                    $token->update(['ended_at' => now(), 'dismissed_at' => now()]);
                } else {
                    $token->delete();
                }

                continue;
            }

            if (! $result->ok()) {
                continue;
            }

            match ($step['action']) {
                RefreshPlanner::END => $token->update(['ended_at' => now()]),
                RefreshPlanner::UPDATE => $token->update(['last_pushed_at' => now(), 'last_state_hash' => LiveActivityPayload::stateHash($state)]),
                RefreshPlanner::START => $token->update(['started_at' => now(), 'last_pushed_at' => now()]),
            };

            if ($state !== null && $step['action'] !== RefreshPlanner::END) {
                Cache::put($lastStateKey, $state, 86400);
            }
        }
    }
}
