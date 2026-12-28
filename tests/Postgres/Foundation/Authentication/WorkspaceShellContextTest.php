<?php

namespace Tests\Postgres\Foundation\Authentication;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\Authorization\Models\Permission;
use Modules\Foundation\User\Models\User;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Foundation\Concerns\CreatesFoundationData;
use Tests\PostgresTestCase;

class WorkspaceShellContextTest extends PostgresTestCase
{
    use CreatesFoundationData, RefreshDatabase;

    private function fixture(): array
    {
        $company = $this->createCompany();
        $property = $this->createProperty($company, ['name' => 'Synthetic selected property']);
        $foreignCompany = $this->createCompany();
        $foreignProperty = $this->createProperty($foreignCompany, ['name' => 'Synthetic foreign property']);
        $actor = User::create([
            'name' => 'Synthetic Shell Actor', 'email' => 'shell-context@example.test',
            'password' => 'password', 'is_active' => true, 'email_verified_at' => now(),
        ]);
        $actor->properties()->attach($property->id, ['is_default' => true, 'status' => 'active', 'joined_at' => now()]);
        app(CurrentPropertyService::class)->setPropertyId($property->id);
        setPermissionsTeamId($property->id);
        $actor->givePermissionTo(Permission::findOrCreate('purchasing.vendor.view', 'web'));
        app(CurrentPropertyService::class)->clear();
        auth()->forgetGuards();

        return [$company, $property, $actor, $foreignCompany, $foreignProperty];
    }

    private function login($company, $actor): void
    {
        $response = $this->withSession(['login.tenant_id' => $company->id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $response->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue())->withCredentials();
        $this->clearContext();
    }

    private function clearContext(): void
    {
        auth()->forgetGuards();
        app(CurrentPropertyService::class)->clear();
    }

    public function test_real_browser_session_projects_only_the_verified_property(): void
    {
        [$company, $property, $actor, , $foreign] = $this->fixture();
        $this->login($company, $actor);
        $response = $this->get('/operations/procurement?property_id='.$foreign->id);
        $response->assertOk()->assertInertia();
        $this->assertSame(['id' => $property->id, 'name' => $property->name], $response->inertiaProps('activeProperty'));
        $identity = $response->inertiaProps('auth.user');
        $this->assertSame($actor->name, ($identity['data'] ?? $identity)['name']);
        $this->assertStringNotContainsString($foreign->name, $response->getContent());
        $property->update(['name' => 'Synthetic renamed property']);
        $this->clearContext();
        $renamed = $this->get('/operations/procurement')->assertOk()->assertInertia();
        $this->assertSame('Synthetic renamed property', $renamed->inertiaProps('activeProperty.name'));
    }

    public function test_projection_never_falls_back_to_default_property_without_canonical_context(): void
    {
        [$company, $property, $actor] = $this->fixture();
        $request = Request::create('/test-shell');
        $request->setUserResolver(fn () => $actor);
        $this->assertSame($property->id, $actor->defaultProperty()->id);
        $projection = app(HandleInertiaRequests::class)->share($request)['activeProperty'];
        $this->assertNull($projection());
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put(['current_property_id' => $property->id, 'active_company_id' => $company->id, 'auth_epoch' => $actor->auth_epoch]);
        $this->assertNull($projection());
        // A process-local explicit ID plus synthetic session keys are not a
        // recorded Laravel web-session binding and cannot produce metadata.
        app(CurrentPropertyService::class)->setPropertyId($property->id);
        $this->assertNull($projection());
    }

    public function test_foreign_compatibility_and_company_binding_withhold_projection(): void
    {
        [$company, $property, $actor, $foreignCompany, $foreign] = $this->fixture();
        $this->login($company, $actor);
        $this->get('/operations/procurement')->assertOk()->assertInertia();
        // Use the actual recorded session and explicitly exercise the display
        // projection with conflicting context. No test-only production route.
        $request = Request::create('/test-shell');
        $request->setUserResolver(fn () => $actor);
        $request->setLaravelSession(app('session')->driver());
        $projection = app(HandleInertiaRequests::class)->share($request)['activeProperty'];
        $this->assertSame($property->id, $projection()['id']);
        $request->session()->put('active_property_id', $foreign->id);
        $this->assertNull($projection());
        $request->session()->put('active_property_id', $property->id);
        $request->session()->put('active_company_id', $foreignCompany->id);
        $this->assertNull($projection());
    }

    public function test_revoked_membership_cannot_render_shell_data(): void
    {
        [$company, $property, $actor] = $this->fixture();
        $this->login($company, $actor);
        $this->get('/operations/procurement')->assertOk()->assertInertia();
        DB::table('property_user')->where('user_id', $actor->id)->where('property_id', $property->id)->delete();
        $this->clearContext();
        $response = $this->getJson('/operations/procurement');
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('activeProperty', $response->getContent());
    }
    public function test_revoked_web_session_cannot_render_shell_data(): void
    {
        [$company, $property, $actor] = $this->fixture();
        $this->login($company, $actor);
        $this->get('/operations/procurement')->assertOk()->assertInertia();
        DB::table('user_sessions')->where('user_id', $actor->id)->where('property_id', $property->id)->delete();
        $this->clearContext();
        $response = $this->getJson('/operations/procurement');
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('activeProperty', $response->getContent());
    }
}
