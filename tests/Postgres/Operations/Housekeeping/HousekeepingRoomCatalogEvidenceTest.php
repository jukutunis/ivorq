<?php

namespace Tests\Postgres\Operations\Housekeeping;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Operations\Housekeeping\Enums\RoomCleanlinessStatusEnum;
use Modules\Operations\Housekeeping\Repositories\RoomRepository;
use Modules\Operations\Housekeeping\Services\HousekeepingRoomCatalogService;
use Modules\Operations\Housekeeping\Services\RoomService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Operations\Concerns\CreatesOperationsData;
use Tests\PostgresTestCase;

class HousekeepingRoomCatalogEvidenceTest extends PostgresTestCase
{
    use CreatesOperationsData, RefreshDatabase;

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
        $room = app(RoomService::class)->create(['property_id' => $property->id, 'room_number' => '101', 'room_type' => 'standard']);
        $from = CarbonImmutable::now('UTC')->addDay()->toDateString();
        $until = CarbonImmutable::now('UTC')->addDays(8)->toDateString();

        return [$property, $actor, $room, $from, $until];
    }

    private function deny(callable $call, int $status): void
    {
        try {
            $call();
            $this->fail('Expected denial.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        } catch (ModelNotFoundException) {
            $this->assertSame(404, $status);
        }
    }

    public function test_explicit_certification_stable_property_type_and_history_with_catalogue_changes(): void
    {
        [$property, , $room, $from, $until] = $this->fixture();
        $catalog = app(HousekeepingRoomCatalogService::class);
        $repo = app(RoomRepository::class);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
        $first = $catalog->inspect();
        $this->assertSame(1, $first['revision']);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $first['state']);
        $cert = $catalog->certify($from, $until, $first['revision'], $first['source_digest']);
        $this->assertSame(HousekeepingRoomCatalogService::CERTIFIED, $cert['state']);
        $this->assertSame($room->id, $cert['rooms'][0]['room_id']);
        $stableType = $cert['rooms'][0]['room_type_id'];
        $this->assertSame($cert, $catalog->project($from, $until));
        $this->assertSame($cert, $catalog->certify($from, $until, $first['revision'], $first['source_digest']));
        $this->assertSame(1, DB::table('housekeeping_catalog_certifications')->count());
        $this->deny(fn () => $catalog->certify($from, CarbonImmutable::parse($until)->addDay()->toDateString(), 1, $first['source_digest']), 409);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, CarbonImmutable::parse($until)->addDay()->toDateString())['state']);
        $repo->update($room->id, ['room_name' => 'Name only']);
        $this->assertSame(1, $catalog->inspect()['revision']);
        $this->assertSame($cert, $catalog->project($from, $until));
        app(RoomService::class)->changeCleanlinessStatus($room->id, RoomCleanlinessStatusEnum::Clean);
        $this->assertSame(1, $catalog->inspect()['revision']);
        $this->assertSame($cert, $catalog->project($from, $until));
        $repo->update($room->id, ['room_type' => 'deluxe']);
        $second = $catalog->inspect();
        $this->assertSame(2, $second['revision']);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
        $this->deny(fn () => $catalog->certify($from, $until, 1, $first['source_digest']), 409);
        $next = $catalog->certify($from, $until, 2, $second['source_digest']);
        $this->assertNotSame($stableType, $next['rooms'][0]['room_type_id']);
        $repo->update($room->id, ['room_type' => 'standard']);
        $third = $catalog->inspect();
        $thirdCert = $catalog->certify($from, $until, 3, $third['source_digest']);
        $this->assertSame($stableType, $thirdCert['rooms'][0]['room_type_id']);
        $this->assertCount(3, $catalog->history());
        $this->assertSame([3, 2, 1], array_column($catalog->changes(), 'revision'));
        $this->assertTrue($repo->delete($room->id));
        $this->assertSame(4, $catalog->inspect()['revision']);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
        $this->assertCount(3, $catalog->history());
        $archived = $catalog->retainedCertificate($cert['certificate_id']);
        $this->assertSame('CATALOG_RETAINED_EVIDENCE', $archived['state']);
        $this->assertSame($cert['rooms'], $archived['rooms']);
        $this->assertSame($from, $archived['valid_from']);
        $this->assertDatabaseHas('housekeeping_catalog_changes', ['property_id' => $property->id, 'revision' => 4, 'change_kind' => 'retired']);
        $this->assertSoftDeleted('rooms', ['id' => $room->id]);
    }

    public function test_authority_scope_and_fresh_membership_for_owner_writes_and_reads(): void
    {
        [$property, $actor, $room, $from, $until] = $this->fixture();
        $foreign = $this->createProperty($this->createCompany());
        $foreignAdmin = $this->createPropertyAdmin($foreign);
        $this->actingAs($foreignAdmin);
        app(CurrentPropertyService::class)->setId($foreign->id);
        $foreignRoom = app(RoomRepository::class)->create(['property_id' => $foreign->id, 'room_number' => '101', 'room_type' => 'standard']);
        $foreignCatalog = app(HousekeepingRoomCatalogService::class);
        $foreignPreview = $foreignCatalog->inspect();
        $foreignCert = $foreignCatalog->certify($from, $until, 1, $foreignPreview['source_digest']);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        $repo = app(RoomRepository::class);
        $catalog = app(HousekeepingRoomCatalogService::class);
        $this->deny(fn () => $repo->create(['property_id' => $foreign->id, 'room_number' => '102', 'room_type' => 'standard']), 403);
        $this->deny(fn () => $repo->update($foreignRoom->id, ['room_type' => 'villa']), 404);
        $this->deny(fn () => $repo->delete($foreignRoom->id), 404);
        $this->deny(fn () => $repo->update($room->id, ['property_id' => $foreign->id]), 422);
        $this->deny(fn () => $repo->update($room->id, ['readiness_state' => 'ready_for_sale']), 422);
        $this->assertSame(1, $catalog->inspect()['revision']);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
        $this->assertSame([], $catalog->history());
        $this->deny(fn () => $catalog->retainedCertificate($foreignCert['certificate_id']), 404);
        $this->deny(fn () => $repo->update($room->id, ['is_active' => 'false']), 422);
        $myPreview = $catalog->inspect();
        $mine = $catalog->certify($from, $until, 1, $myPreview['source_digest']);
        $this->assertNotSame($foreignCert['rooms'][0]['room_type_id'], $mine['rooms'][0]['room_type_id']);
        $staff = $this->createUser($property, 'staff');
        $this->actingAs($staff);
        app(CurrentPropertyService::class)->setId($property->id);
        $this->assertSame($mine, $catalog->project($from, $until));
        $this->deny(fn () => $catalog->certify($from, $until, 1, $myPreview['source_digest']), 403);
        $this->deny(fn () => $repo->update($room->id, ['room_type' => 'suite']), 403);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->clear();
        $this->deny(fn () => $catalog->inspect(), 403);
        app(CurrentPropertyService::class)->setId($property->id);
        DB::table('property_user')->where('property_id', $property->id)->where('user_id', $actor->id)->update(['status' => 'inactive']);
        $this->deny(fn () => $catalog->project($from, $until), 403);
        $this->assertSame(2, DB::table('housekeeping_catalog_changes')->count());
    }

    public function test_transaction_rollback_unknown_source_and_changed_timezone_fail_closed(): void
    {
        [$property, , $room, $from, $until] = $this->fixture();
        $repo = app(RoomRepository::class);
        $catalog = app(HousekeepingRoomCatalogService::class);
        $before = $catalog->inspect();
        try {
            DB::transaction(function () use ($repo, $room): void {
                $repo->update($room->id, ['room_type' => 'suite']);
                throw new \RuntimeException('Fixture rollback');
            });
            $this->fail('Expected fixture rollback.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Fixture rollback', $e->getMessage());
        }
        $this->assertSame($before, $catalog->inspect());
        $this->deny(fn () => $catalog->certify(CarbonImmutable::now('UTC')->subDay()->toDateString(), $until, 1, $before['source_digest']), 422);
        $cert = $catalog->certify($from, $until, 1, $before['source_digest']);
        DB::table('rooms')->where('id', $room->id)->update(['room_type' => 'legacy_unknown']);
        $this->assertFalse($catalog->inspect()['known_types']);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
        $this->deny(fn () => $catalog->certify($from, $until, 1, $catalog->inspect()['source_digest']), 409);
        DB::table('rooms')->where('id', $room->id)->update(['room_type' => 'standard']);
        DB::table('properties')->where('id', $property->id)->update(['timezone' => 'Asia/Makassar']);
        $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
        $this->assertSame($cert['certificate_id'], $catalog->history()[0]['id']);
        $this->assertSame('UTC', $catalog->history()[0]['timezone']);
    }

    public function test_migration_refuses_to_discard_retained_evidence(): void
    {
        [$property] = $this->fixture();
        $migration = require base_path('Modules/Operations/Housekeeping/database/migrations/2026_12_26_000001_create_room_catalog_evidence_tables.php');
        try {
            $migration->down();
            $this->fail('Retained owner history cannot be discarded.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Cannot discard retained room catalogue evidence.', $exception->getMessage());
        }
        $this->assertDatabaseHas('housekeeping_catalog_changes', ['property_id' => $property->id, 'revision' => 1]);
    }

    public function test_existing_http_crud_records_revision_for_authenticated_explicit_property(): void
    {
        $property = $this->createProperty($this->createCompany());
        $actor = $this->createPropertyAdmin($property);
        $login = $this->withSession(['login.tenant_id' => $property->company_id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $login->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue());
        $this->post('/operations/rooms', ['room_number' => '919', 'room_type' => 'standard'])->assertRedirect();
        $room = DB::table('rooms')->where('property_id', $property->id)->where('room_number', '919')->firstOrFail();
        $this->assertDatabaseHas('housekeeping_catalog_changes', ['property_id' => $property->id, 'room_id' => $room->id, 'revision' => 1, 'actor_id' => $actor->id]);
        $this->put('/operations/rooms/'.$room->id, ['room_type' => 'villa'])->assertRedirect();
        $this->assertDatabaseHas('housekeeping_catalog_changes', ['property_id' => $property->id, 'room_id' => $room->id, 'revision' => 2]);
        $this->delete('/operations/rooms/'.$room->id)->assertRedirect();
        $this->assertDatabaseHas('housekeeping_catalog_changes', ['property_id' => $property->id, 'room_id' => $room->id, 'revision' => 3, 'change_kind' => 'retired']);
        $this->assertSoftDeleted('rooms', ['id' => $room->id]);
    }
}
