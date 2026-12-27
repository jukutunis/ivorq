<?php

namespace Modules\Foundation\Property\ValueObjects;

/**
 * Immutable arithmetic evidence only; it confers no authority or sellability.
 * A future Foundation writer must certify inputs and persist exact evidence.
 */
final readonly class CapacityPeriodBoundary
{
    public string $digest;

    public function __construct(
        public string $propertyId,
        public string $date,
        public string $versionId,
        public string $versionDigest,
        public string $coverageId,
        public string $coverageDigest,
        public string $zone,
        public string $localAnchor,
        public int $offsetSeconds,
        public string $utc,
        public string $ruleDigest,
    ) {
        $this->digest = hash('sha256', json_encode([
            'capacity-boundary-v1', $propertyId, $date, $versionId, $versionDigest,
            $coverageId, $coverageDigest, $zone, $localAnchor, $offsetSeconds, $utc, $ruleDigest,
        ], JSON_THROW_ON_ERROR));
    }
}
