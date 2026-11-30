<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Dashed\DashedMobileApi\Models\LiveActivityToken;

/**
 * Live Activity tokens from the iOS app. The server uses them to start, update
 * and end activities over APNs (see LiveActivities::refresh()).
 */
class LiveActivityController extends Controller
{
    private const TYPE_RULES = ['required', 'string', 'max:64', 'regex:/^[a-z0-9_.-]+$/'];

    private const TOKEN_RULES = ['required', 'string', 'max:512', 'regex:/^[A-Fa-f0-9]+$/'];

    /**
     * Push-to-start token (iOS 17.2+). One per user, type and environment: a
     * new one replaces the previous.
     */
    public function pushToStartToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'activity_type' => self::TYPE_RULES,
            'token' => self::TOKEN_RULES,
            'environment' => ['required', 'string', 'in:' . implode(',', LiveActivityToken::ENVIRONMENTS)],
        ]);
        $userId = $request->user()->id;
        $token = strtolower($data['token']);

        // A token belongs to exactly one row (and user).
        LiveActivityToken::where('token', $token)
            ->where(fn ($q) => $q->where('user_id', '!=', $userId)->orWhere('kind', '!=', LiveActivityToken::KIND_PUSH_TO_START))
            ->delete();

        LiveActivityToken::where('user_id', $userId)
            ->where('activity_type', $data['activity_type'])
            ->where('kind', LiveActivityToken::KIND_PUSH_TO_START)
            ->where('environment', $data['environment'])
            ->where('token', '!=', $token)
            ->delete();

        LiveActivityToken::updateOrCreate(
            ['token' => $token],
            [
                'user_id' => $userId,
                'activity_type' => $data['activity_type'],
                'kind' => LiveActivityToken::KIND_PUSH_TO_START,
                'environment' => $data['environment'],
                'activity_id' => null,
            ],
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Update token of one running activity. A new token for the same activity
     * replaces the old one and keeps its start time.
     */
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'activity_type' => self::TYPE_RULES,
            'activity_id' => ['required', 'string', 'max:191'],
            'token' => self::TOKEN_RULES,
            'environment' => ['required', 'string', 'in:' . implode(',', LiveActivityToken::ENVIRONMENTS)],
        ]);
        $userId = $request->user()->id;
        $token = strtolower($data['token']);

        $previous = LiveActivityToken::where('user_id', $userId)
            ->where('kind', LiveActivityToken::KIND_UPDATE)
            ->where('activity_id', $data['activity_id'])
            ->get();

        $startedAt = $previous->min('started_at') ?? now();
        $endedAt = $previous->firstWhere('ended_at', '!=', null)?->ended_at;

        LiveActivityToken::where('token', $token)
            ->orWhere(fn ($q) => $q->where('user_id', $userId)
                ->where('kind', LiveActivityToken::KIND_UPDATE)
                ->where('activity_id', $data['activity_id']))
            ->delete();

        LiveActivityToken::create([
            'user_id' => $userId,
            'activity_type' => $data['activity_type'],
            'kind' => LiveActivityToken::KIND_UPDATE,
            'token' => $token,
            'activity_id' => $data['activity_id'],
            'environment' => $data['environment'],
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
        ]);

        return response()->json(['ok' => true]);
    }

    /** The activity ended on the device (dismissed by the user or the system). */
    public function ended(Request $request): JsonResponse
    {
        $data = $request->validate([
            'activity_id' => ['required', 'string', 'max:191'],
        ]);

        LiveActivityToken::where('user_id', $request->user()->id)
            ->where('kind', LiveActivityToken::KIND_UPDATE)
            ->where('activity_id', $data['activity_id'])
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** The user switched this activity off: forget all their tokens for it. */
    public function destroy(Request $request, string $activityType): JsonResponse
    {
        validator(['activity_type' => $activityType], ['activity_type' => self::TYPE_RULES])->validate();

        LiveActivityToken::where('user_id', $request->user()->id)
            ->where('activity_type', $activityType)
            ->delete();

        return response()->json(['ok' => true]);
    }
}
