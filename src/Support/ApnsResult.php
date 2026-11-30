<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Support;

/**
 * Outcome of one APNs request. Status 0 means the request never got an answer
 * (connection error, APNs not configured).
 */
final class ApnsResult
{
    /** 400 reasons that mean the token itself is no good and should be dropped. */
    private const INVALID_TOKEN_REASONS = ['BadDeviceToken', 'Unregistered'];

    public function __construct(
        public readonly int $status,
        public readonly ?string $reason = null,
        public readonly ?string $apnsId = null,
    ) {
    }

    public function ok(): bool
    {
        return $this->status === 200;
    }

    /** The caller should delete the token: APNs will never accept it again. */
    public function tokenInvalid(): bool
    {
        return $this->status === 410
            || ($this->status === 400 && in_array($this->reason, self::INVALID_TOKEN_REASONS, true));
    }
}
