<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Shared\Services\CurrentPropertyService;
use Inertia\Middleware;
use Modules\Foundation\User\Http\Resources\UserResource;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'auth' => [
                'user'        => $request->user() ? new UserResource($request->user()) : null,
                'permissions' => fn() => $request->user()
                    ? $request->user()->getAllPermissions()->pluck('name')->values()->toArray()
                    : [],
            ],
            // Resolve after the existing authenticated-security middleware has
            // established the explicit server-bound Property. This is display data only.
            'activeProperty' => fn () => $this->activeProperty($request),
            'flash' => [
                'success' => fn() => $request->session()->get('success'),
                'error'   => fn() => $request->session()->get('error'),
            ],
        ]);
    }
    /** @return array{id: string, name: string}|null */
    private function activeProperty(Request $request): ?array
    {
        $user = $request->user();
        if (! $user || ! $request->hasSession()) {
            return null;
        }

        $session = $request->session();
        $propertyId = $session->get('current_property_id');
        $companyId = $session->get('active_company_id');
        $compatibilityId = $session->get('active_property_id');
        $explicit = app(CurrentPropertyService::class)->getExplicitPropertyId();

        if (! is_string($propertyId) || $propertyId === ''
            || ! is_string($companyId) || $companyId === ''
            || $explicit !== $propertyId
            || ($compatibilityId !== null && $compatibilityId !== $propertyId)) {
            return null;
        }

        // No default-property fallback, no requested ID, and no new access gate.
        // Repeat the narrow read predicate so display metadata cannot outlive
        // a revoked membership or web-session binding.
        $digest = hash('sha256', "IVORQ-WEB-SESSION-V1\0".$session->getId());
        $property = DB::table('property_user')
            ->join('properties', 'properties.id', '=', 'property_user.property_id')
            ->join('companies', 'companies.id', '=', 'properties.company_id')
            ->join('users', 'users.id', '=', 'property_user.user_id')
            ->join('user_sessions', function ($join) use ($digest): void {
                $join->on('user_sessions.user_id', '=', 'users.id')
                    ->on('user_sessions.property_id', '=', 'properties.id')
                    ->on('user_sessions.auth_epoch', '=', 'users.auth_epoch')
                    ->where('user_sessions.web_session_digest', $digest);
            })
            ->where('users.id', $user->id)
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at')
            ->where('users.auth_epoch', (int) $session->get('auth_epoch', -1))
            ->where('property_user.status', 'active')
            ->where('properties.id', $propertyId)
            ->where('properties.company_id', $companyId)
            ->where('properties.is_active', true)
            ->whereNull('properties.deleted_at')
            ->where('companies.is_active', true)
            ->whereNull('companies.deleted_at')
            ->first(['properties.id', 'properties.name']);

        return $property ? ['id' => $property->id, 'name' => $property->name] : null;
    }
}
