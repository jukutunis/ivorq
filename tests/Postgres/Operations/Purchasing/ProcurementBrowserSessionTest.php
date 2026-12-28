<?php

namespace Tests\Postgres\Operations\Purchasing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\User\Models\User;
use Modules\Operations\Purchasing\Models\Vendor;
use Modules\Operations\Purchasing\Models\VendorCategory;
use Shared\Services\CurrentPropertyService;
use Modules\Foundation\Authorization\Models\Permission;
use Tests\Feature\Foundation\Concerns\CreatesFoundationData;
use Tests\PostgresTestCase;

class ProcurementBrowserSessionTest extends PostgresTestCase
{
    use CreatesFoundationData, RefreshDatabase;

    private function fixture(bool $canMutate = true): array
    {
        $company = $this->createCompany();
        $property = $this->createProperty($company);
        $actor = User::create([
            'name' => 'Synthetic procurement actor',
            'email' => 'procurement-browser@example.test',
            'password' => 'password',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $actor->properties()->attach($property->id, [
            'is_default' => true, 'status' => 'active', 'joined_at' => now(),
        ]);
        app(CurrentPropertyService::class)->setPropertyId($property->id);
        setPermissionsTeamId($property->id);
        foreach (['purchasing.vendor.view', 'purchasing.vendor.create', 'purchasing.vendor.edit', 'purchasing.vendor.approve'] as $permission) {
            $model = Permission::findOrCreate($permission, 'web');
            if ($canMutate || $permission === 'purchasing.vendor.view') {
                $actor->givePermissionTo($model);
            }
        }
        $category = VendorCategory::create([
            'property_id' => $property->id, 'category_code' => 'LOCAL', 'name' => 'Synthetic local category',
        ]);
        $foreignCompany = $this->createCompany();
        $foreignProperty = $this->createProperty($foreignCompany);
        app(CurrentPropertyService::class)->setPropertyId($foreignProperty->id);
        $foreignCategory = VendorCategory::create([
            'property_id' => $foreignProperty->id, 'category_code' => 'FOREIGN', 'name' => 'Synthetic foreign category',
        ]);
        $foreignVendor = Vendor::create([
            'company_id' => $foreignCompany->id, 'vendor_category_id' => $foreignCategory->id,
            'vendor_code' => 'FOREIGN', 'name' => 'Synthetic foreign vendor', 'is_active' => true, 'is_approved' => false,
        ]);
        app(CurrentPropertyService::class)->clear();
        auth()->forgetGuards();
        return [$company, $property, $actor, $category, $foreignVendor];
    }

    private function login($company, $actor): void
    {
        $login = $this->withSession(['login.tenant_id' => $company->id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $login->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue())->withCredentials();
        auth()->forgetGuards();
        app(CurrentPropertyService::class)->clear();
    }

    private function payload($category): array
    {
        return ['vendor_category_id' => $category->id, 'vendor_code' => 'F24-SYNTHETIC', 'name' => 'Synthetic local vendor'];
    }

    public function test_all_browser_mutations_map_to_the_original_controller_with_web_security(): void
    {
        $router = app('router');
        $routes = $router->getRoutes();
        $expected = [
            'vendors.store', 'vendors.update', 'vendors.approve',
            'purchase-requests.store', 'purchase-requests.update', 'purchase-requests.submit',
            'purchase-requests.revise', 'purchase-requests.approve', 'purchase-requests.reject', 'purchase-requests.cancel',
            'purchase-orders.store', 'purchase-orders.update', 'purchase-orders.submit',
            'purchase-orders.revise', 'purchase-orders.approve', 'purchase-orders.reject',
            'purchase-orders.issue', 'purchase-orders.cancel',
        ];
        $actual = collect($routes->getRoutes())->filter(fn ($route) =>
            str_starts_with((string) $route->getName(), 'operations.procurement.actions.')
        )->map(fn ($route) => substr($route->getName(), strlen('operations.procurement.actions.')))->values()->all();
        $this->assertEqualsCanonicalizing($expected, $actual);
        foreach ($expected as $name) {
            $legacy = $routes->getByName('purchasing.'.$name);
            $browser = $routes->getByName('operations.procurement.actions.'.$name);
            $this->assertNotNull($legacy);
            $this->assertNotNull($browser);
            $this->assertSame($legacy->getActionName(), $browser->getActionName());
            $this->assertSame('operations/procurement/actions/'.substr($legacy->uri(), strlen('purchasing/')), $browser->uri());
            $this->assertSame(str_ends_with($name, '.update') ? ['PUT'] : ['POST'], $browser->methods());
            $middleware = $router->gatherRouteMiddleware($browser);
            $this->assertContains(\Illuminate\Session\Middleware\StartSession::class, $middleware);
            $this->assertContains(\Modules\Foundation\Authentication\Http\Middleware\EnsureAuthenticatedSecurity::class, $middleware);
            $this->assertContains(\Modules\Foundation\Authorization\Http\Middleware\SetPermissionTeamIdMiddleware::class, $middleware);
            $this->assertContains(\Modules\Foundation\Authentication\Http\Middleware\EnsureActivePropertyContext::class, $middleware);
            $this->assertNotContains(\Illuminate\Session\Middleware\StartSession::class, $router->gatherRouteMiddleware($legacy));
        }
    }

    public function test_browser_actions_maintain_company_and_permission_boundaries(): void
    {
        [$company, $property, $actor, $category, $foreign] = $this->fixture();
        $path = '/operations/procurement/actions/vendors';
        $this->postJson($path, $this->payload($category))->assertUnauthorized();
        $this->login($company, $actor);
        $this->get('/operations/procurement')->assertOk();
        $this->postJson($path, $this->payload($category) + ['company_id' => $foreign->company_id])->assertUnprocessable();
        $created = $this->postJson($path, $this->payload($category))->assertCreated()->json('data.id');
        $this->assertIsString($created);
        $this->assertDatabaseHas('vendors', ['id' => $created, 'company_id' => $company->id, 'is_approved' => false]);
        $this->putJson($path.'/'.$foreign->id, ['name' => 'Must not change'])->assertForbidden();
        $this->assertDatabaseHas('vendors', ['id' => $foreign->id, 'name' => 'Synthetic foreign vendor', 'is_approved' => false]);
        $this->putJson($path.'/'.$created, ['name' => 'Synthetic local edit'])->assertOk()->assertJsonPath('data.name', 'Synthetic local edit');
        DB::table('user_sessions')->where('user_id', $actor->id)->where('property_id', $property->id)->delete();
        auth()->forgetGuards();
        app(CurrentPropertyService::class)->clear();
        $this->postJson($path.'/'.$created.'/approve')->assertUnauthorized();
        $this->assertDatabaseHas('vendors', ['id' => $created, 'is_approved' => false]);
    }

    public function test_browser_action_remains_denied_without_mutation_permission(): void
    {
        [$company, , $actor, $category] = $this->fixture(false);
        $this->login($company, $actor);
        $this->get('/operations/procurement')->assertOk();
        $this->postJson('/operations/procurement/actions/vendors', $this->payload($category))->assertForbidden();
        $this->assertDatabaseMissing('vendors', ['vendor_code' => 'F24-SYNTHETIC']);
    }
}
