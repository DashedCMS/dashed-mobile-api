<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\LiveActivities;

/**
 * Decides, for one user, which pushes a refresh sends: start, update, end or
 * nothing. Pure (plain arrays and unix seconds), so the rules are testable
 * without a database or APNs.
 *
 * Token snapshots are arrays with:
 *   id (int), started_at (?int), last_pushed_at (?int), last_state_hash (?string)
 */
final class RefreshPlanner
{
    /** iOS ends an activity after 8 hours; replace it a little earlier. */
    public const MAX_AGE = 27000; // 7.5 h

    /** Never send a push-to-start twice within this many seconds. */
    public const START_COOLDOWN = 60;

    /**
     * After a start that the app never confirmed with an update token, wait
     * this long before trying again, also for an alert: every push-to-start
     * creates a new activity, so a device that cannot report back (locked
     * phone, app not running) would otherwise stack activities. An alert in
     * this window is not lost: its body stays as 'melding' in the next state.
     */
    public const UNCONFIRMED_START_RETRY = 900;

    /** Minimum seconds between two updates without an alert. */
    public const MIN_UPDATE_INTERVAL = 30;

    /** An unchanged state is re-sent (to keep stale-date fresh) after this. */
    public const SAME_STATE_INTERVAL = 60;

    public const START = 'start';

    public const UPDATE = 'update';

    public const END = 'end';

    /**
     * @param string|null $stateHash Hash of the new state; null = nothing to show.
     * @param array<int, array<string, mixed>> $openUpdateTokens Update tokens not ended yet.
     * @param array<int, array<string, mixed>> $pushToStartTokens
     * @param int|null $lastUpdateTokenAt When the newest update token (ended or not) was registered.
     * @param bool $dismissed The device ended an activity itself since the state was last empty:
     *                        only an alert may start a new one.
     * @return array<int, array{action: string, id: int}>
     */
    public static function plan(?string $stateHash, bool $hasAlert, array $openUpdateTokens, array $pushToStartTokens, ?int $lastUpdateTokenAt, int $now, bool $dismissed = false): array
    {
        $actions = [];

        if ($stateHash === null) {
            foreach ($openUpdateTokens as $token) {
                $actions[] = ['action' => self::END, 'id' => (int) $token['id']];
            }

            return $actions;
        }

        $fresh = [];
        foreach ($openUpdateTokens as $token) {
            $startedAt = $token['started_at'] ?? null;
            if ($startedAt !== null && $now - (int) $startedAt >= self::MAX_AGE) {
                $actions[] = ['action' => self::END, 'id' => (int) $token['id']];
            } else {
                $fresh[] = $token;
            }
        }

        if ($fresh !== []) {
            foreach ($fresh as $token) {
                if ($hasAlert || self::updateDue($token, $stateHash, $now)) {
                    $actions[] = ['action' => self::UPDATE, 'id' => (int) $token['id']];
                }
            }

            return $actions;
        }

        if ($dismissed && ! $hasAlert) {
            return $actions;
        }

        foreach ($pushToStartTokens as $token) {
            $startedAt = $token['started_at'] ?? null;

            if ($startedAt !== null) {
                $since = $now - (int) $startedAt;

                if ($since < self::START_COOLDOWN) {
                    continue;
                }

                $confirmed = $lastUpdateTokenAt !== null && $lastUpdateTokenAt >= (int) $startedAt;
                if (! $confirmed && $since < self::UNCONFIRMED_START_RETRY) {
                    continue;
                }
            }

            $actions[] = ['action' => self::START, 'id' => (int) $token['id']];
        }

        return $actions;
    }

    /** @param array<string, mixed> $token */
    private static function updateDue(array $token, string $stateHash, int $now): bool
    {
        $lastPushedAt = $token['last_pushed_at'] ?? null;
        if ($lastPushedAt === null) {
            return true;
        }

        $since = $now - (int) $lastPushedAt;
        if ($since < self::MIN_UPDATE_INTERVAL) {
            return false;
        }

        return ! (($token['last_state_hash'] ?? null) === $stateHash && $since < self::SAME_STATE_INTERVAL);
    }
}
