<?php

namespace Modules\Operations\PMS\Services;

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Foundation\Authentication\Services\AuthenticatedSecurityService;
use Modules\Foundation\User\Models\User;
use Shared\Services\CurrentPropertyService;
use Spatie\Permission\PermissionRegistrar;

/** PMS commands require an explicit, active Property membership and team permission. */
class PmsPropertyAuthority
{
    public function __construct(private CurrentPropertyService $currentProperty) {}

    public function require(string $permission): array
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $actor->is_active && ! $actor->trashed(), 403);
        abort_unless(DB::table('users')->where('id', $actor->id)
            ->where('is_active', true)->whereNull('deleted_at')->exists(), 403);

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
            // Direct service calls may have no session, but still need explicit context.
        }

        $propertyId = $explicit ?? $sessionProperty;
        abort_unless(is_string($propertyId) && $propertyId !== '', 403);
        abort_if($explicit !== null && $sessionProperty !== null && $explicit !== $sessionProperty, 403);
        abort_if($compatibility !== null && $compatibility !== $propertyId, 403);
        abort_if($sessionProperty !== null && ! is_string($sessionCompany), 403);

        $valid = DB::table('properties')
            ->join('companies', 'companies.id', '=', 'properties.company_id')
            ->join('property_user', 'property_user.property_id', '=', 'properties.id')
            ->where('properties.id', $propertyId)
            ->when($sessionCompany !== null, fn ($q) => $q->where('properties.company_id', $sessionCompany))
            ->where('properties.is_active', true)->whereNull('properties.deleted_at')
            ->where('companies.is_active', true)->whereNull('companies.deleted_at')
            ->where('property_user.user_id', $actor->id)
            ->where('property_user.status', 'active')->exists();
        abort_unless($valid, 403);

        $freshActor = User::query()->whereKey($actor->id)->where('is_active', true)->first();
        abort_unless($freshActor && (int) $freshActor->auth_epoch === (int) $actor->auth_epoch, 403);
        abort_unless($this->hasPermission($freshActor, $propertyId, $permission), 403);
        $this->currentProperty->setPropertyId($propertyId);

        return [$freshActor, $propertyId];
    }

    /**
     * Coordinate the existing Property gate with actual identity/session revocation.
     * On PostgreSQL NO KEY UPDATE still excludes domain writers taking UPDATE or
     * NO KEY UPDATE, without blocking their security-audit FK KEY SHARE checks.
     */
    public function lockForMutation(User $actor, string $propertyId, string $permission): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $lock = DB::getDriverName() === 'pgsql' ? 'for no key update' : true;

        abort_unless(DB::table('properties')->where('id', $propertyId)->lock($lock)->first(), 403);

        // Same actor and ordering as epoch writers: hold the user row before
        // touching credential evidence. Audit FK KEY SHARE remains compatible.
        abort_unless(DB::table('users')->where('id', $actor->id)
            ->where('is_active', true)->whereNull('deleted_at')->lock($lock)->first(), 403);
        $fresh = $this->assertSameAuthority($actor, $propertyId, $permission);

        $request = request();
        $token = auth()->user()?->currentAccessToken();
        if ($request->route() !== null || $token instanceof PersonalAccessToken
            || ($request->hasSession() && $request->session()->has('auth_epoch'))) {
            // Lock only the exact routed credential, never a token row before
            // its session (revokeOne takes the session row first).
            $session = DB::table('user_sessions')->where('user_id', $actor->id)
                ->where('property_id', $propertyId)->where('auth_epoch', (int) $actor->auth_epoch);
            if ($token instanceof PersonalAccessToken) {
                $session->where('channel', 'api')->where('token_id', $token->id);
            } else {
                abort_unless($request->hasSession(), 403);
                $digest = hash('sha256', "IVORQ-WEB-SESSION-V1\0".$request->session()->getId());
                $session->where('channel', 'web')->where('web_session_digest', $digest);
            }
            abort_unless($session->lock($lock)->first(), 403);

            if ($token instanceof PersonalAccessToken) {
                // A cached Sanctum model and surviving session do not prove
                // that its token still exists. Take the actual token row only
                // AFTER the session, matching revokeOne's order. The row stays
                // locked for the remainder of this domain transaction.
                $persisted = PersonalAccessToken::query()->whereKey($token->id)
                    ->where('tokenable_type', $actor->getMorphClass())
                    ->where('tokenable_id', $actor->id)
                    ->where('property_id', $propertyId)
                    ->where('auth_epoch', (int) $actor->auth_epoch)
                    ->lock($lock)->first();
                abort_unless($persisted && is_string($token->token) && is_string($persisted->token)
                    && hash_equals($persisted->token, $token->token), 403);
                $token = $persisted;
            }

            // A security writer may have committed while the session or token
            // lock was waiting. Recheck current authority and credential.
            $fresh = $this->assertSameAuthority($actor, $propertyId, $permission);
            abort_unless(app(AuthenticatedSecurityService::class)->valid($fresh, $request, $token), 403);
        }
    }

    private function assertSameAuthority(User $actor, string $propertyId, string $permission): User
    {
        [$fresh, $current] = $this->require($permission);
        abort_unless($current === $propertyId && $fresh->id === $actor->id
            && (int) $fresh->auth_epoch === (int) $actor->auth_epoch, 403);

        return $fresh;
    }

    public function hasPermission(User $actor, string $propertyId, string $permission): bool
    {
        $freshActor = User::query()->whereKey($actor->id)->where('is_active', true)->first();
        if (! $freshActor) {
            return false;
        }
        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($propertyId);
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            return $freshActor->hasPermissionTo($permission);
        } finally {
            setPermissionsTeamId($previousTeamId);
        }
    }
}
