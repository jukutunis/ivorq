<?php

namespace Modules\Foundation\Authorization\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\Authorization\Models\Role;
use Modules\Foundation\Authorization\Repositories\RoleRepository;
use Modules\Foundation\Property\Models\Property;
use Modules\Foundation\User\Models\User;
use Shared\Services\CurrentPropertyService;
use Spatie\Permission\PermissionRegistrar;

class RoleService
{
    public function __construct(
        private RoleRepository $roleRepository,
        private ProtectedRoleGovernanceGuard $governanceGuard,
        private CurrentPropertyService $currentProperty,
    ) {}

    public function allForProperty(?string $propertyId = null): Collection
    {
        return $this->roleRepository->allForProperty($propertyId);
    }

    public function findForProperty(string $id, string $propertyId): Role
    {
        return $this->roleRepository->findForProperty($id, $propertyId);
    }

    public function create(string $name, ?string $propertyId = null): Role
    {
        $this->assertActorAuthority($propertyId, 'role.create');
        $this->governanceGuard->assertGenericNameAllowed($name);
        setPermissionsTeamId($propertyId);

        return $this->roleRepository->create([
            'name' => $name,
            'guard_name' => 'web',
            'property_id' => $propertyId,
        ]);
    }

    public function syncPermissionsForProperty(string $roleId, string $propertyId, array $permissions): Role
    {
        $this->assertActorAuthority($propertyId, 'role.edit');

        return DB::transaction(function () use ($roleId, $propertyId, $permissions): Role {
            $this->lockPropertyForRoleMutation($propertyId, 'role.edit');
            $role = $this->findForProperty($roleId, $propertyId);
            $canonicalNames = $this->governanceGuard->assertGenericMutationAllowed($role, $permissions);

            $updated = $this->roleRepository->syncPermissions($role, $canonicalNames);
            $this->invalidatePermissionsAfterCommit();

            return $updated;
        });
    }

    public function deleteForProperty(string $id, string $propertyId): bool
    {
        $this->assertActorAuthority($propertyId, 'role.delete');

        return DB::transaction(function () use ($id, $propertyId): bool {
            $this->lockPropertyForRoleMutation($propertyId, 'role.delete');
            $this->governanceGuard->assertGenericMutationAllowed($this->findForProperty($id, $propertyId));

            $deleted = $this->roleRepository->deleteForProperty($id, $propertyId);
            if ($deleted) {
                $this->invalidatePermissionsAfterCommit();
            }

            return $deleted;
        });
    }

    private function invalidatePermissionsAfterCommit(): void
    {
        // Spatie also invalidates during the mutation. A shared cache can be
        // repopulated from the pre-commit snapshot until the outer commit.
        DB::afterCommit(static fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
    }

    private function lockPropertyForRoleMutation(string $propertyId, string $permission): void
    {
        // Same Property-first row gate as PMS and membership lifecycle; no
        // generic scoped role sync/delete can interleave with the PMS gate.
        $lock = DB::getDriverName() === 'pgsql' ? 'for no key update' : true;
        abort_unless(DB::table('properties')->where('id', $propertyId)
            ->where('is_active', true)->whereNull('deleted_at')->lock($lock)->first(), 403);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertActorAuthority($propertyId, $permission, true);
    }

    private function assertActorAuthority(?string $propertyId, string $permission, bool $recheckEpoch = false): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $propertyId !== null
            && $this->currentProperty->getExplicitPropertyId() === $propertyId, 403);

        $authoritativeActor = User::query()->whereKey($actor->id)->where('is_active', true)->first();
        $property = Property::query()
            ->whereKey($propertyId)
            ->where('is_active', true)
            ->whereHas('company', fn ($query) => $query->where('is_active', true))
            ->first();
        abort_unless($authoritativeActor && (! $recheckEpoch || (int) $authoritativeActor->auth_epoch === (int) $actor->auth_epoch)
            && $property && $authoritativeActor->properties()
            ->where('properties.id', $propertyId)
            ->wherePivot('status', 'active')
            ->exists(), 403);

        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($propertyId);
        try {
            abort_unless($authoritativeActor->can($permission), 403);
        } finally {
            setPermissionsTeamId($previousTeamId);
        }
    }
}
