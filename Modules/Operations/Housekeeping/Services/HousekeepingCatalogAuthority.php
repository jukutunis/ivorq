<?php

namespace Modules\Operations\Housekeeping\Services;

use Illuminate\Support\Facades\DB;
use Modules\Foundation\User\Models\User;
use Shared\Services\CurrentPropertyService;
use Spatie\Permission\PermissionRegistrar;

/** Explicit Property-scoped catalogue authority; no default Property or new role grant. */
class HousekeepingCatalogAuthority
{
    public function __construct(private CurrentPropertyService $currentProperty) {}

    public function require(string $permission): array
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->is_active && ! $actor->trashed(), 403);
        $explicit = $this->currentProperty->getExplicitPropertyId();
        $sessionProperty = null;
        $sessionCompany = null;
        $compatibility = null;
        try {
            if (request()->hasSession()) {
                $sessionProperty = request()->session()->get('current_property_id');
                $sessionCompany = request()->session()->get('active_company_id');
                $compatibility = request()->session()->get('active_property_id');
            }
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
        abort_unless($fresh, 403);
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($propertyId);
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            abort_unless($fresh->hasPermissionTo($permission), 403);
        } finally {
            setPermissionsTeamId($previous);
        }
        $this->currentProperty->setPropertyId($propertyId);

        return [$fresh, $propertyId];
    }
}
