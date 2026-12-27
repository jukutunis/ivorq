<?php

namespace Modules\Foundation\Property\ValueObjects;

final readonly class CapacityPeriodWindow
{
    public string $digest;

    public function __construct(
        public CapacityPeriodBoundary $start,
        public CapacityPeriodBoundary $end,
        public int $elapsedSeconds,
    ) {
        $this->digest = hash('sha256', json_encode([
            'capacity-window-v1', $start->digest, $end->digest, $elapsedSeconds,
        ], JSON_THROW_ON_ERROR));
    }
}
