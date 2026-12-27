<?php

namespace Modules\Foundation\Property\ValueObjects;

use InvalidArgumentException;

/** Exact selection from the future purpose authority; not itself a permission. */
final readonly class CapacityPeriodReadSelection
{
    /**
     * @param list<array{version_id:string,version_digest:string,coverage_id:string,coverage_digest:string}> $timeline
     */
    public function __construct(
        public string $companyId,
        public string $propertyId,
        public string $night,
        public string $authorityDigest,
        public array $timeline,
        public ?string $windowDigest,
    ) {
        if ($companyId === '' || $propertyId === '' || $night === '' || ! self::digest($authorityDigest)
            || ($windowDigest !== null && ! self::digest($windowDigest))
            || ! array_is_list($timeline)) {
            throw new InvalidArgumentException('Invalid capacity-period read selection.');
        }
        foreach ($timeline as $row) {
            if (! is_array($row) || array_keys($row) !== ['version_id', 'version_digest', 'coverage_id', 'coverage_digest']
                || ! is_string($row['version_id']) || trim($row['version_id']) === ''
                || ! is_string($row['coverage_id']) || trim($row['coverage_id']) === ''
                || ! self::digest($row['version_digest']) || ! self::digest($row['coverage_digest'])) {
                throw new InvalidArgumentException('Invalid capacity-period timeline reference.');
            }
        }
    }

    public function sameAs(self $other): bool
    {
        return $this->companyId === $other->companyId && $this->propertyId === $other->propertyId
            && $this->night === $other->night && $this->authorityDigest === $other->authorityDigest
            && $this->timeline === $other->timeline && $this->windowDigest === $other->windowDigest;
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }
}
