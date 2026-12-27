<?php

namespace Modules\Operations\PMS\ValueObjects;

/** Nonbinding physical room arithmetic only; not commercial availability. */
final readonly class PhysicalRoomCapacityEvidence
{
    public const STATE = 'PHYSICAL_CAPACITY_NON_BINDING';

    public string $state;

    public int $eligibleCount;

    public int $blockedCount;

    public int $unblockedPhysicalCount;

    public string $digest;

    /** @param list<string> $eligibleRoomIds @param list<string> $blockedRoomIds */
    public function __construct(
        public string $companyId,
        public string $propertyId,
        public string $night,
        public string $exclusiveEndDate,
        public string $windowDigest,
        public string $roomTypeId,
        public string $cataloguePacketDigest,
        public string $engineeringPacketDigest,
        public string $pmsPacketDigest,
        public array $eligibleRoomIds,
        public array $blockedRoomIds,
    ) {
        $this->state = self::STATE;
        $this->eligibleCount = count($eligibleRoomIds);
        $this->blockedCount = count($blockedRoomIds);
        $this->unblockedPhysicalCount = $this->eligibleCount - $this->blockedCount;
        $this->digest = hash('sha256', json_encode(['physical-capacity-result-v1', $companyId,
            $propertyId, $night, $exclusiveEndDate, $windowDigest, $roomTypeId,
            $cataloguePacketDigest, $engineeringPacketDigest, $pmsPacketDigest,
            $eligibleRoomIds, $blockedRoomIds], JSON_THROW_ON_ERROR));
    }
}
