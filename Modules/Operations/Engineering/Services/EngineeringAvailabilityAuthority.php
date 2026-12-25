<?php

namespace Modules\Operations\Engineering\Services;

use Illuminate\Support\Facades\DB;
use Modules\Foundation\User\Models\User;
use Shared\Services\CurrentPropertyService;
use Spatie\Permission\PermissionRegistrar;

/** Explicit Property-scoped technical availability authority; no default Property or new role grant. */
class EngineeringAvailabilityAuthority
{
    public function __construct(private CurrentPropertyService $currentProperty) {}

    public function underGate(User $actor, string $permission, callable $work): mixed
    {
        [, $propertyId] = $this->require($actor, $permission);

        return DB::transaction(function () use ($actor, $permission, $work, $propertyId) {
            $property = DB::table('properties')->where('id', $propertyId)->lockForUpdate()->first();
            abort_unless($property, 403);
            [$fresh, $current] = $this->require($actor, $permission);
            abort_unless($current === $propertyId, 403);

            return $work($fresh, $propertyId, $property);
        });
    }

    public function require(User $actor, string $permission): array
    {
        abort_if(auth()->check() && auth()->id() !== $actor->id, 403);
        abort_unless($actor instanceof User && $actor->is_active && ! $actor->trashed(), 403);
        $explicit = $this->currentProperty->getExplicitPropertyId();
        $sessionProperty = null;
        $sessionCompany = null;
        $compatibility = null;
        try {
            $sessionProperty = session('current_property_id');
            $sessionCompany = session('active_company_id');
            $compatibility = session('active_property_id');
        } catch (\Throwable) {
            // Direct calls still require an explicit Property.
        }
        $propertyId = $explicit ?? $sessionProperty;
        abort_unless(is_string($propertyId) && $propertyId !== '', 403);
        abort_if($explicit !== null && $sessionProperty !== null && $explicit !== $sessionProperty, 403);
        abort_if($compatibility !== null && $compatibility !== $propertyId, 403);
        abort_if($sessionProperty !== null && ! is_string($sessionCompany), 403);
        $valid = DB::table('properties')->join('companies', 'companies.id', '=', 'properties.company_id')
            ->join('property_user', 'property_user.property_id', '=', 'properties.id')
            ->where('properties.id', $propertyId)
            ->when($sessionCompany !== null, fn ($q) => $q->where('properties.company_id', $sessionCompany))
            ->where('properties.is_active', true)->whereNull('properties.deleted_at')
            ->where('companies.is_active', true)->whereNull('companies.deleted_at')
            ->where('property_user.user_id', $actor->id)->where('property_user.status', 'active')->exists();
        abort_unless($valid, 403);
        $fresh = User::query()->whereKey($actor->id)->where('is_active', true)->first();
        abort_unless($fresh && (int) $fresh->auth_epoch === (int) $actor->auth_epoch, 403);
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($propertyId);
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            abort_unless($fresh->checkPermissionTo($permission), 403);
        } finally {
            setPermissionsTeamId($previous);
        }
        $this->currentProperty->setPropertyId($propertyId);

        return [$fresh, $propertyId];
    }
}
