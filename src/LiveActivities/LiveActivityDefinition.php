<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\LiveActivities;

use Dashed\DashedCore\Models\User;

/**
 * One server-driven Live Activity type (for example 'productie'), registered
 * by the host app with LiveActivities::register().
 */
interface LiveActivityDefinition
{
    /** Name of the Swift ActivityAttributes struct, e.g. 'ProductieAttributes'. */
    public function attributesType(): string;

    /**
     * Static attributes sent with a push-to-start.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array;

    /**
     * Users that may receive this activity. Users with tokens that are not in
     * this list get their running activity ended.
     *
     * @return iterable<User>
     */
    public function recipients(): iterable;

    /**
     * Content state for this user, or null when there is nothing to show (the
     * running activity is ended).
     *
     * @return array<string, mixed>|null
     */
    public function state(User $user): ?array;
}
