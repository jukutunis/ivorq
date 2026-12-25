<?php

namespace Tests\Postgres\Operations\PMS;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Operations\PMS\Models\RoomBlock;
use Modules\Operations\PMS\Repositories\RoomBlockRepository;
use Modules\Operations\PMS\Services\AvailabilityService;
use Modules\Operations\PMS\Services\ReservationService;
use Modules\Operations\PMS\Services\RoomBlockService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

class PmsRoomBlockDeletionAuthorityTest extends PostgresTestCase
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
        $block = app(RoomBlockService::class)->create([
            'room_id' => $room->id, 'block_type' => 'out_of_order',
            'start_at' => '2027-01-10 00:00:00', 'end_at' => '2027-01-14 00:00:00',
        ]);

        return [$property, $actor, $room, $block];
    }

    private function assertDenied(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('Expected denial.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            if ($status === 409) {
                $this->assertSame(RoomBlock::DELETION_DISABLED, $exception->getMessage());
            }
        } catch (ModelNotFoundException) {
            $this->assertSame(404, $status);
        }
    }

    private function row(string $id): array
    {
        return (array) DB::table('room_blocks')->where('id', $id)->firstOrFail();
    }

    private function auditCount(string $id): int
    {
        return DB::table('audit_logs')->where('auditable_id', $id)->count();
    }

    private function activityCount(string $id): int
    {
        return DB::table('activity_logs')->where('subject_id', $id)->count();
    }

    public function test_active_block_cannot_be_deleted_via_service_repository_or_model_and_release_preserves_history(): void
    {
        [$property, $actor, $room, $block] = $this->fixture();
        $blocks = app(RoomBlockService::class);
        $availability = app(AvailabilityService::class);
        $before = $this->row($block->id);
        $auditBefore = $this->auditCount($block->id);
        $activityBefore = $this->activityCount($block->id);
        $this->assertSame(0, $availability->availableCount('standard', '2027-01-10', '2027-01-12'));

        $this->assertDenied(fn () => $blocks->delete($block->id), 409);
        $this->assertDenied(fn () => app(RoomBlockRepository::class)->delete($block->id), 409);
        $this->assertDenied(fn () => $block->fresh()->delete(), 409);
        $this->assertDenied(fn () => $block->fresh()->deleteQuietly(), 409);
        $this->assertDenied(fn () => $block->fresh()->forceDelete(), 409);
        $this->assertDenied(fn () => $block->fresh()->forceDeleteQuietly(), 409);
        $this->assertSame($before, $this->row($block->id));
        $this->assertSame($auditBefore, $this->auditCount($block->id));
        $this->assertSame($activityBefore, $this->activityCount($block->id));
        $this->assertSame(0, $availability->availableCount('standard', '2027-01-10', '2027-01-12'));

        $released = $blocks->release($block->id);
        $this->assertSame('released', $released->status->value);
        $this->assertSame($actor->id, $released->released_by);
        $this->assertNotNull($released->released_at);
        $this->assertSame(1, $availability->availableCount('standard', '2027-01-10', '2027-01-12'));
        $terminal = $this->row($block->id);
        $releaseAudit = $this->auditCount($block->id);
        $this->assertSame($activityBefore + 1, $this->activityCount($block->id));
        $this->assertDenied(fn () => $blocks->delete($block->id), 409);
        $this->assertSame($terminal, $this->row($block->id));
        $this->assertSame($releaseAudit, $this->auditCount($block->id));
        $this->assertSame($activityBefore + 1, $this->activityCount($block->id));
        $this->assertNull($terminal['deleted_at']);

        $expired = $blocks->create(['room_id' => $room->id, 'block_type' => 'out_of_order',
            'start_at' => '2026-01-01 00:00:00', 'end_at' => '2026-01-02 00:00:00']);
        $this->assertSame('expired', $blocks->expire($expired->id)->status->value);
        $expiredBefore = $this->row($expired->id);
        $this->assertDenied(fn () => $blocks->delete($expired->id), 409);
        $this->assertSame($expiredBefore, $this->row($expired->id));
        $this->assertNull($expiredBefore['deleted_at']);
    }

    public function test_scope_and_permissions_are_required_before_the_denial_and_no_rows_change(): void
    {
        [$property, $actor, , $block] = $this->fixture();
        $foreign = $this->createProperty($this->createCompany());
        $foreignBlock = $this->makePmsRoomBlock($this->makePmsRoom($foreign));
        app(CurrentPropertyService::class)->setId($property->id);
        $this->actingAs($actor);
        $service = app(RoomBlockService::class);
        $before = $this->row($block->id);
        $foreignBefore = $this->row($foreignBlock->id);
        $this->assertDenied(fn () => $service->delete($foreignBlock->id), 404);
        $this->assertDenied(fn () => $service->delete((string) Str::ulid()), 404);
        app(CurrentPropertyService::class)->clear();
        $this->assertDenied(fn () => $service->delete($block->id), 403);
        app(CurrentPropertyService::class)->setId($property->id);
        DB::table('property_user')->where('property_id', $property->id)->where('user_id', $actor->id)
            ->update(['status' => 'inactive']);
        $this->assertDenied(fn () => $service->delete($block->id), 403);
        DB::table('property_user')->where('property_id', $property->id)->where('user_id', $actor->id)
            ->update(['status' => 'active']);
        $roleId = DB::table('roles')->where('name', 'property-admin')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'pms.room-block.delete')->value('id');
        $actor->load('roles', 'permissions');
        DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        $this->assertDenied(fn () => $service->delete($block->id), 403);
        $this->assertSame($before, $this->row($block->id));
        $this->assertSame($foreignBefore, $this->row($foreignBlock->id));
    }

    public function test_http_delete_rejects_active_and_released_blocks_and_foreign_ids(): void
    {
        $property = $this->createProperty($this->createCompany());
        $actor = $this->createPropertyAdmin($property);
        $room = $this->makePmsRoom($property);
        $block = $this->makePmsRoomBlock($room, ['start_at' => '2027-01-10 00:00:00', 'end_at' => '2027-01-14 00:00:00']);
        $foreign = $this->createProperty($this->createCompany());
        $foreignBlock = $this->makePmsRoomBlock($this->makePmsRoom($foreign));
        $before = $this->row($block->id);
        $foreignBefore = $this->row($foreignBlock->id);
        $path = '/operations/pms/room-blocks/'.$block->id;
        $this->deleteJson($path)->assertUnauthorized();
        $login = $this->withSession(['login.tenant_id' => $property->company_id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $login->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue())->withCredentials();
        $this->deleteJson($path)->assertStatus(409)->assertJsonPath('message', RoomBlock::DELETION_DISABLED);
        $this->deleteJson('/operations/pms/room-blocks/'.$foreignBlock->id)->assertNotFound();
        $this->assertSame($foreignBefore, $this->row($foreignBlock->id));
        $this->assertSame($before, $this->row($block->id));
        $this->postJson($path.'/release')->assertOk()->assertJsonPath('message', 'Room block released.');
        $released = $this->row($block->id);
        $this->assertSame('released', $released['status']);
        $this->deleteJson($path)->assertStatus(409)->assertJsonPath('message', RoomBlock::DELETION_DISABLED);
        $this->assertSame($released, $this->row($block->id));
        $this->assertNull($released['deleted_at']);
        $roleId = DB::table('roles')->where('name', 'property-admin')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'pms.room-block.delete')->value('id');
        DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        $this->deleteJson($path)->assertForbidden();
        $this->assertSame($released, $this->row($block->id));
    }

    public function test_confirm_remains_blocked_after_delete_denial_until_authorized_release(): void
    {
        [$property, , , $block] = $this->fixture();
        $guest = $this->makePmsGuest($property);
        $reservations = app(ReservationService::class);
        $reservation = $reservations->create([
            'primary_guest_id' => $guest->id, 'arrival_date' => '2027-01-10',
            'departure_date' => '2027-01-12', 'reserved_room_type' => 'standard',
        ]);
        $blocks = app(RoomBlockService::class);
        $this->assertDenied(fn () => $blocks->delete($block->id), 409);
        try {
            $reservations->confirm($reservation->id);
            $this->fail('A denied delete must not create availability.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('availability', $exception->errors());
        }
        $this->assertSame('tentative', $reservation->fresh()->status->value);
        $blocks->release($block->id);
        $this->assertSame('confirmed', $reservations->confirm($reservation->id)->status->value);
        $this->assertSame('released', $block->fresh()->status->value);
        $this->assertNull($block->fresh()->deleted_at);
    }
}
