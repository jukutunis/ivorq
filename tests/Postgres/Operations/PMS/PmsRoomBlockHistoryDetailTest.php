<?php

namespace Tests\Postgres\Operations\PMS;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Operations\PMS\Services\RoomBlockService;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

class PmsRoomBlockHistoryDetailTest extends PostgresTestCase
{
    use CreatesPmsData, RefreshDatabase;

    protected function tearDown(): void
    {
        app(CurrentPropertyService::class)->clear();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $property = $this->createProperty($this->createCompany());
        $actor = $this->createPropertyAdmin($property);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        $room = $this->makePmsRoom($property);
        $service = app(RoomBlockService::class);
        $block = $service->create([
            'room_id' => $room->id, 'block_type' => 'out_of_order', 'reason' => 'maintenance',
            'start_at' => '2027-01-10 00:00:00', 'end_at' => '2027-01-14 00:00:00',
            'notes' => 'synthetic current block private note',
        ]);
        $service->update($block->id, ['reason' => 'cleaning']);
        $service->release($block->id);
        $legacy = $this->makePmsRoomBlock($this->makePmsRoom($property));
        $foreign = $this->makePmsRoomBlock($this->makePmsRoom($this->createProperty($this->createCompany())));
        app(CurrentPropertyService::class)->clear();
        auth()->forgetGuards();

        return [$property, $actor, $block, $legacy, $foreign];
    }

    private function login($property, $actor): void
    {
        $login = $this->withSession(['login.tenant_id' => $property->company_id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $login->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue())->withCredentials();
    }

    private function detail(string $id)
    {
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request()) ?? '';

        return $this->get('/operations/pms/room-blocks/'.$id, [
            'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => $version,
        ]);
    }

    public function test_routed_detail_returns_scoped_timeline_and_legacy_unknown_without_exposing_history_notes(): void
    {
        [$property, $actor, $block, $legacy, $foreign] = $this->fixture();
        $this->getJson('/operations/pms/room-blocks/'.$block->id)->assertUnauthorized();
        $this->login($property, $actor);
        $response = $this->detail($block->id)->assertOk()
            ->assertJsonPath('component', 'Operations/PMS/RoomBlocks/Show')
            ->assertJsonPath('props.room_block.id', $block->id)
            ->assertJsonPath('props.room_block.status.value', 'released')
            ->assertJsonPath('props.room_block_history.status', 'observed_consistent')
            ->assertJsonPath('props.room_block_history.historical_completeness_verified', false)
            ->assertJsonCount(3, 'props.room_block_history.entries')
            ->assertJsonPath('props.room_block_history.entries.0.operation', 'create')
            ->assertJsonPath('props.room_block_history.entries.1.operation', 'update')
            ->assertJsonPath('props.room_block_history.entries.2.operation', 'release')
            ->assertJsonPath('props.room_block_history.entries.2.after.status', 'released')
            ->assertJsonPath('props.room_block_history.entries.0.before', null);
        $history = $response->json('props.room_block_history');
        $json = json_encode($history, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('synthetic current block private note', $json);
        $this->assertStringNotContainsString($actor->email, $json);
        $this->detail($legacy->id)->assertOk()
            ->assertJsonPath('props.room_block_history.status', 'unobserved')
            ->assertJsonCount(0, 'props.room_block_history.entries');
        $this->detail($foreign->id)->assertNotFound();

        // Corrupt the current reference using a synthetic legacy fixture only.
        DB::table('room_blocks')->where('id', $legacy->id)->update(['room_id' => $foreign->room_id]);
        $this->detail($legacy->id)->assertNotFound();
        $this->assertSame(3, DB::table('pms_room_block_changes')->where('property_id', $property->id)->count());
    }

    public function test_routed_view_only_access_and_current_permission_revocation(): void
    {
        [$property, $actor, $block] = $this->fixture();
        $this->login($property, $actor);
        $role = DB::table('roles')->where('name', 'property-admin')->value('id');
        $edit = DB::table('permissions')->where('name', 'pms.room-block.edit')->value('id');
        DB::table('role_has_permissions')->where('role_id', $role)->where('permission_id', $edit)->delete();
        $this->detail($block->id)->assertOk()->assertJsonPath('props.room_block_history.status', 'observed_consistent');
        $this->postJson('/operations/pms/room-blocks/'.$block->id.'/release')->assertForbidden();
        $view = DB::table('permissions')->where('name', 'pms.room-block.view')->value('id');
        DB::table('role_has_permissions')->where('role_id', $role)->where('permission_id', $view)->delete();
        $this->detail($block->id)->assertForbidden();
    }
}
