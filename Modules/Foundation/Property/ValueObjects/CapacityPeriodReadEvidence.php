<?php

namespace Modules\Foundation\Property\ValueObjects;

/** Minimal, nonbinding technical window; not available room count or sellability. */
final readonly class CapacityPeriodReadEvidence
{
    public function __construct(
        public string $propertyId,
        public string $night,
        public string $exclusiveEndDate,
        public string $startUtc,
        public string $endUtc,
        public int $elapsedSeconds,
        public string $startBoundaryDigest,
        public string $endBoundaryDigest,
        public string $windowDigest,
    ) {}
}
