<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Dashed\DashedMobileApi\LiveActivities\RefreshPlanner;

class RefreshPlannerTest extends TestCase
{
    private const NOW = 1_764_500_000;

    public function test_null_state_ends_every_open_activity(): void
    {
        $plan = RefreshPlanner::plan(null, false, [self::token(1), self::token(2)], [self::token(9)], null, self::NOW);

        $this->assertSame([['action' => 'end', 'id' => 1], ['action' => 'end', 'id' => 2]], $plan);
    }

    public function test_starts_when_there_is_no_open_activity(): void
    {
        $plan = RefreshPlanner::plan('h', false, [], [self::token(9)], null, self::NOW);
        $this->assertSame([['action' => 'start', 'id' => 9]], $plan);

        // Nothing to start with.
        $this->assertSame([], RefreshPlanner::plan('h', false, [], [], null, self::NOW));
    }

    public function test_no_second_start_within_a_minute_even_with_alert(): void
    {
        $p2s = self::token(9, startedAgo: 30);

        $this->assertSame([], RefreshPlanner::plan('h', true, [], [$p2s], null, self::NOW));
    }

    public function test_unconfirmed_start_waits_also_for_an_alert(): void
    {
        $p2s = self::token(9, startedAgo: 120);

        // Start not confirmed by an update token: wait.
        $this->assertSame([], RefreshPlanner::plan('h', false, [], [$p2s], null, self::NOW));
        // An alert does not start another activity either (it would stack a new one).
        $this->assertSame([], RefreshPlanner::plan('h', true, [], [$p2s], null, self::NOW));
        $late = self::token(9, startedAgo: RefreshPlanner::UNCONFIRMED_START_RETRY - 1);
        $this->assertSame([], RefreshPlanner::plan('h', true, [], [$late], null, self::NOW));
        // Confirmed (an update token came in after the start, activity since ended): start again.
        $this->assertSame([['action' => 'start', 'id' => 9]], RefreshPlanner::plan('h', false, [], [$p2s], self::NOW - 100, self::NOW));
        // Long enough ago: retry.
        $old = self::token(9, startedAgo: RefreshPlanner::UNCONFIRMED_START_RETRY);
        $this->assertSame([['action' => 'start', 'id' => 9]], RefreshPlanner::plan('h', false, [], [$old], null, self::NOW));
        $this->assertSame([['action' => 'start', 'id' => 9]], RefreshPlanner::plan('h', true, [], [$old], null, self::NOW));
    }

    public function test_updates_an_open_activity_instead_of_starting(): void
    {
        $open = self::token(1, startedAgo: 600, pushedAgo: 120, hash: 'old');

        $this->assertSame([['action' => 'update', 'id' => 1]], RefreshPlanner::plan('new', false, [$open], [self::token(9)], self::NOW - 600, self::NOW));
    }

    public function test_skips_updates_that_come_too_soon(): void
    {
        // Changed state, but pushed 10 s ago.
        $recent = self::token(1, startedAgo: 600, pushedAgo: 10, hash: 'old');
        $this->assertSame([], RefreshPlanner::plan('new', false, [$recent], [], null, self::NOW));

        // Same state, pushed 45 s ago: skip; changed state after 45 s: update.
        $same = self::token(1, startedAgo: 600, pushedAgo: 45, hash: 'h');
        $this->assertSame([], RefreshPlanner::plan('h', false, [$same], [], null, self::NOW));
        $this->assertSame([['action' => 'update', 'id' => 1]], RefreshPlanner::plan('other', false, [$same], [], null, self::NOW));

        // Same state after a minute: refresh anyway (keeps stale-date ahead).
        $minute = self::token(1, startedAgo: 600, pushedAgo: 60, hash: 'h');
        $this->assertSame([['action' => 'update', 'id' => 1]], RefreshPlanner::plan('h', false, [$minute], [], null, self::NOW));
    }

    public function test_alert_always_updates(): void
    {
        $recent = self::token(1, startedAgo: 600, pushedAgo: 2, hash: 'h');

        $this->assertSame([['action' => 'update', 'id' => 1]], RefreshPlanner::plan('h', true, [$recent], [], null, self::NOW));
    }

    public function test_replaces_an_activity_close_to_the_8_hour_limit(): void
    {
        $old = self::token(1, startedAgo: RefreshPlanner::MAX_AGE, pushedAgo: 120, hash: 'h');
        $p2s = self::token(9, startedAgo: RefreshPlanner::MAX_AGE);

        $this->assertSame(
            [['action' => 'end', 'id' => 1], ['action' => 'start', 'id' => 9]],
            RefreshPlanner::plan('h', false, [$old], [$p2s], self::NOW - RefreshPlanner::MAX_AGE + 5, self::NOW),
        );
    }

    public function test_dismissed_activity_only_restarts_with_an_alert(): void
    {
        $p2s = self::token(9, startedAgo: 3600);

        $this->assertSame([], RefreshPlanner::plan('h', false, [], [$p2s], self::NOW - 3000, self::NOW, dismissed: true));
        $this->assertSame([['action' => 'start', 'id' => 9]], RefreshPlanner::plan('h', true, [], [$p2s], self::NOW - 3000, self::NOW, dismissed: true));
        // Once dismissed is cleared (state was empty), a normal start is back.
        $this->assertSame([['action' => 'start', 'id' => 9]], RefreshPlanner::plan('h', false, [], [$p2s], self::NOW - 3000, self::NOW, dismissed: false));
    }

    public function test_dismissal_does_not_block_updates_of_another_open_activity(): void
    {
        $open = self::token(1, startedAgo: 600, pushedAgo: 120, hash: 'old');

        $this->assertSame([['action' => 'update', 'id' => 1]], RefreshPlanner::plan('new', false, [$open], [], null, self::NOW, dismissed: true));
    }

    public function test_starts_on_every_push_to_start_token(): void
    {
        $plan = RefreshPlanner::plan('h', false, [], [self::token(8), self::token(9)], null, self::NOW);

        $this->assertSame([['action' => 'start', 'id' => 8], ['action' => 'start', 'id' => 9]], $plan);
    }

    /** @return array<string, mixed> */
    private static function token(int $id, ?int $startedAgo = null, ?int $pushedAgo = null, ?string $hash = null): array
    {
        return [
            'id' => $id,
            'started_at' => $startedAgo === null ? null : self::NOW - $startedAgo,
            'last_pushed_at' => $pushedAgo === null ? null : self::NOW - $pushedAgo,
            'last_state_hash' => $hash,
        ];
    }
}
