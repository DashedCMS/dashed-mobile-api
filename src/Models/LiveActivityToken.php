<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Models;

use Dashed\DashedCore\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An APNs token for an iOS Live Activity. A push_to_start token lets the server
 * start a new activity on the device; an update token belongs to one running
 * activity (activity_id) and is used for update and end pushes.
 */
class LiveActivityToken extends Model
{
    public const KIND_PUSH_TO_START = 'push_to_start';

    public const KIND_UPDATE = 'update';

    public const ENVIRONMENTS = ['sandbox', 'production'];

    protected $table = 'dashed__live_activity_tokens';

    protected $guarded = [];

    protected $casts = [
        'started_at' => 'datetime',
        'last_pushed_at' => 'datetime',
        'ended_at' => 'datetime',
        'dismissed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
