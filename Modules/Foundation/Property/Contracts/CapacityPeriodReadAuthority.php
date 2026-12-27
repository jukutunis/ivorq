<?php

namespace Modules\Foundation\Property\Contracts;

use Modules\Foundation\Property\ValueObjects\CapacityPeriodReadSelection;

/**
 * Dormant F8 seam. No production binding or implementation.
 *
 * A future reviewed implementation must verify real actor, Company/Property,
 * current purpose permission, membership, epoch and credential, approve exact
 * selection and retain the required authority locks on the under-gate call.
 * Throw generic AuthorizationException if denied. Null window digest means
 * unknown evidence for an otherwise authorized scope, NOT a grant.
 */
interface CapacityPeriodReadAuthority
{
    public function select(string $propertyId, string $night): CapacityPeriodReadSelection;
}
