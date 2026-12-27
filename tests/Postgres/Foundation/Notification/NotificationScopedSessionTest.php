<?php

namespace Tests\Postgres\Foundation\Notification;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\Notification\Models\AppNotification;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Foundation\Concerns\CreatesFoundationData;
use Tests\PostgresTestCase;

class NotificationScopedSessionTest extends PostgresTestCase
{
    use CreatesFoundationData, RefreshDatabase;

    protected function tearDown(): void
    {
        app(CurrentPropertyService::class)->clear();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $company = $this->createCompany();
        $property = $this->createProperty($company);
        $otherProperty = $this->createProperty($company);
        $actor = $this->createPropertyAdmin($property);
        $actor->properties()->attach($otherProperty->id, [
            'status' => 'active', 'is_default' => false, 'joined_at' => now(),
        ]);
        $otherUser = $this->createPropertyAdmin($property);
        $make = fn ($p, $u, $title) => AppNotification::create([
            'property_id' => $p->id, 'user_id' => $u->id, 'type' => 'TestType',
            'title' => $title, 'body' => 'Synthetic fixture', 'is_read' => false,
        ]);
        $one = $make($property, $actor, 'Local first');
        $two = $make($property, $actor, 'Local second');
        $foreign = $make($otherProperty, $actor, 'Foreign property');
        $other = $make($property, $otherUser, 'Another user');
        app(CurrentPropertyService::class)->clear();
        auth()->forgetGuards();

        return [$company, $property, $otherProperty, $actor, $one, $two, $foreign, $other];
    }

    private function rawRead(string $id): bool
    {
        return (bool) DB::table('app_notifications')->where('id', $id)->value('is_read');
    }

    private function webLogin($company, $actor): void
    {
        $login = $this->withSession(['login.tenant_id' => $company->id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $login->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue())->withCredentials();
    }

    public function test_web_session_can_list_count_and_mark_only_own_active_property_notifications(): void
    {
        [$company, $property, $foreignProperty, $actor, $one, $two, $foreign, $other] = $this->fixture();
        $this->getJson('/notifications/data')->assertUnauthorized();
        $this->webLogin($company, $actor);
        $this->get('/notifications')->assertOk();
        $this->getJson('/notifications/unread-count')->assertOk()->assertJsonPath('count', 2);
        $response = $this->getJson('/notifications/data?per_page=1')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonCount(1, 'data');
        $this->assertNotNull($response->json('next_page_url'));
        $response = $this->getJson('/notifications/data?per_page=20')->assertOk()->assertJsonCount(2, 'data');
        $this->assertEqualsCanonicalizing([$one->id, $two->id], array_column($response->json('data'), 'id'));
        $this->assertStringNotContainsString($foreign->id, $response->getContent());
        $this->assertStringNotContainsString($other->id, $response->getContent());
        $this->getJson('/notifications/data', ['X-Property-ID' => $foreignProperty->id])->assertForbidden();
        $this->getJson('/notifications/unread-count', ['X-Property-ID' => $property->id])->assertOk()->assertJsonPath('count', 2);
        $this->putJson('/notifications/'.$foreign->id.'/read')->assertNotFound();
        $this->putJson('/notifications/'.$other->id.'/read')->assertNotFound();
        $this->assertFalse($this->rawRead($foreign->id));
        $this->assertFalse($this->rawRead($other->id));

        $this->putJson('/notifications/'.$one->id.'/read')->assertOk()->assertJsonPath('success', true);
        $this->getJson('/notifications/unread-count')->assertOk()->assertJsonPath('count', 1);
        $this->postJson('/notifications/mark-all-read', [], ['X-Property-ID' => $foreignProperty->id])->assertForbidden();
        $this->assertFalse($this->rawRead($two->id));
        $this->postJson('/notifications/mark-all-read')->assertOk()->assertJsonPath('success', true);
        $this->getJson('/notifications/unread-count')->assertOk()->assertJsonPath('count', 0);
        $this->assertTrue($this->rawRead($one->id));
        $this->assertTrue($this->rawRead($two->id));
        $this->assertFalse($this->rawRead($foreign->id));
        $this->assertFalse($this->rawRead($other->id));
    }

    public function test_api_token_retains_same_routes_envelope_and_authoritative_property(): void
    {
        [$company, $property, $foreignProperty, $actor, $one, $two, $foreign, $other] = $this->fixture();
        $this->getJson('/api/notifications')->assertUnauthorized();
        $token = $this->postJson('/auth/login', [
            'company_id' => $company->id, 'email' => $actor->email, 'password' => 'password',
        ])->assertOk()->json('token');
        $this->assertIsString($token);
        auth()->forgetGuards();
        app(CurrentPropertyService::class)->clear();
        $this->withToken($token);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('count', 2);
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/notifications', ['X-Property-ID' => $foreignProperty->id])->assertForbidden();
        $this->putJson('/api/notifications/'.$foreign->id.'/read')->assertNotFound();
        $this->putJson('/api/notifications/'.$other->id.'/read')->assertNotFound();
        $this->putJson('/api/notifications/'.$one->id.'/read')->assertOk()->assertJsonPath('success', true);
        $this->postJson('/api/notifications/mark-all-read')->assertOk()->assertJsonPath('success', true);
        $this->assertTrue($this->rawRead($one->id));
        $this->assertTrue($this->rawRead($two->id));
        $this->assertFalse($this->rawRead($foreign->id));
        $this->assertFalse($this->rawRead($other->id));
        DB::table('user_sessions')->where('user_id', $actor->id)->where('property_id', $property->id)->delete();
        auth()->forgetGuards();
        app(CurrentPropertyService::class)->clear();
        $this->getJson('/api/notifications/unread-count')->assertUnauthorized();
    }

    public function test_revoked_web_session_cannot_read_or_mutate_notifications(): void
    {
        [$company, $property, , $actor, $one] = $this->fixture();
        $this->webLogin($company, $actor);
        $this->getJson('/notifications/unread-count')->assertOk()->assertJsonPath('count', 2);
        DB::table('user_sessions')->where('user_id', $actor->id)->where('property_id', $property->id)->delete();
        app(CurrentPropertyService::class)->clear();
        $this->putJson('/notifications/'.$one->id.'/read')->assertUnauthorized();
        $this->assertFalse($this->rawRead($one->id));
    }
}
