<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Dashed\DashedMobileApi\Models\LiveActivityToken;

/**
 * Live Activity tokens from the iOS app. The server uses them to start, update
 * and end activities over APNs (see LiveActivities::refresh()).
 *
 * Every write and delete is limited to the signed-in user's own rows. A token
 * that is already registered to another account is refused (422) instead of
 * moved: the app removes its tokens on logout (DELETE), so a legitimate
 * account switch on one device never hits this.
 */
class LiveActivityController extends Controller
{
    private const TYPE_RULES = ['required', 'string', 'max:64', 'regex:/^[a-z0-9_.-]+$/'];

    private const TOKEN_RULES = ['required', 'string', 'max:512', 'regex:/^[A-Fa-f0-9]+$/'];

    /**
     * Push-to-start token (iOS 17.2+). One per device: with a device_id a new
     * token replaces that device's previous one for the same type and
     * environment; other devices of the user keep theirs. Without a device_id
     * old tokens stay until APNs rejects them.
     */
    public function pushToStartToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'activity_type' => self::TYPE_RULES,
            'token' => self::TOKEN_RULES,
            'environment' => ['required', 'string', 'in:' . implode(',', LiveActivityToken::ENVIRONMENTS)],
            'device_id' => ['nullable', 'string', 'max:191'],
        ]);
        $userId = (int) $request->user()->id;
        $token = strtolower($data['token']);
        $deviceId = $data['device_id'] ?? null;

        DB::transaction(function () use ($data, $userId, $token, $deviceId): void {
            $existing = LiveActivityToken::where('token', $token)->lockForUpdate()->first();
            self::guardOwner($existing, $userId);

            if ($deviceId !== null) {
                LiveActivityToken::where('user_id', $userId)
                    ->where('activity_type', $data['activity_type'])
                    ->where('kind', LiveActivityToken::KIND_PUSH_TO_START)
                    ->where('environment', $data['environment'])
                    ->where('device_id', $deviceId)
                    ->where('token', '!=', $token)
                    ->delete();
            }

            $attributes = [
                'user_id' => $userId,
                'activity_type' => $data['activity_type'],
                'kind' => LiveActivityToken::KIND_PUSH_TO_START,
                'environment' => $data['environment'],
                'device_id' => $deviceId,
                'activity_id' => null,
            ];

            if ($existing !== null && $existing->kind !== LiveActivityToken::KIND_PUSH_TO_START) {
                // Own update row with this token: it can't be both.
                $existing->delete();
                $existing = null;
            }

            $existing !== null
                ? $existing->update($attributes)
                : LiveActivityToken::create($attributes + ['token' => $token]);
        });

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
        $userId = (int) $request->user()->id;
        $token = strtolower($data['token']);

        DB::transaction(function () use ($data, $userId, $token): void {
            self::guardOwner(LiveActivityToken::where('token', $token)->lockForUpdate()->first(), $userId);

            $previous = LiveActivityToken::where('user_id', $userId)
                ->where('kind', LiveActivityToken::KIND_UPDATE)
                ->where('activity_id', $data['activity_id'])
                ->get();

            $startedAt = $previous->min('started_at') ?? now();
            $endedAt = $previous->firstWhere('ended_at', '!=', null)?->ended_at;

            LiveActivityToken::where('user_id', $userId)
                ->where(fn ($q) => $q->where('token', $token)
                    ->orWhere(fn ($q) => $q->where('kind', LiveActivityToken::KIND_UPDATE)->where('activity_id', $data['activity_id'])))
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
        });

        return response()->json(['ok' => true]);
    }

    /**
     * The activity ended on the device. If the server had not ended it, the
     * user (or iOS) removed it: remember that, so it is not started again
     * without an alert until there has been nothing to show.
     */
    public function ended(Request $request): JsonResponse
    {
        $data = $request->validate([
            'activity_id' => ['required', 'string', 'max:191'],
        ]);

        LiveActivityToken::where('user_id', $request->user()->id)
            ->where('kind', LiveActivityToken::KIND_UPDATE)
            ->where('activity_id', $data['activity_id'])
            ->whereNull('ended_at')
            ->update(['ended_at' => now(), 'dismissed_at' => now()]);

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

    private static function guardOwner(?LiveActivityToken $existing, int $userId): void
    {
        if ($existing !== null && (int) $existing->user_id !== $userId) {
            throw ValidationException::withMessages(['token' => 'Dit token hoort bij een ander account.']);
        }
    }
}
