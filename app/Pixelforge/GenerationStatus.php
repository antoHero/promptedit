<?php

declare(strict_types=1);

namespace App\Pixelforge;

enum GenerationStatus: string
{
    /** Saved locally, not yet accepted by Pixelforge (the submit job hasn't succeeded yet). */
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * Position in the lifecycle. A generation only ever moves to a HIGHER rank, which is what makes
     * duplicate and out-of-order events harmless: stale events have a lower or equal rank and are ignored.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Queued => 1,
            self::Processing => 2,
            self::Succeeded, self::Failed => 3,
        };
    }

    public function isFinal(): bool
    {
        return $this->rank() === 3;
    }
}
