<?php

namespace Tests\Postgres\Operations\PMS;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Operations\PMS\Services\RoomBlockService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

class PmsRoomBlockObservedHistoryTest extends PostgresTestCase
{
    use CreatesPmsData, RefreshDatabase;

    private const TABLE = 'pms_room_block_changes';

    protected function tearDown(): void
    {
        app(CurrentPropertyService::class)->clear();
        $this->travelBack();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $property = $this->createProperty($this->createCompany());
        $actor = $this->createPropertyAdmin($property);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);

        return [$property, $actor, app(RoomBlockService::class)];
    }

    private function history(string $propertyId): array
    {
        return DB::table(self::TABLE)->where('property_id', $propertyId)->orderBy('revision')->get()
            ->map(function ($row) {
                $row->before_state = $row->before_state === null ? null : json_decode($row->before_state, true, 512, JSON_THROW_ON_ERROR);
                $row->after_state = json_decode($row->after_state, true, 512, JSON_THROW_ON_ERROR);
                return (array) $row;
            })->all();
    }

    private function createBlock(RoomBlockService $service, string $roomId, array $overrides = [])
    {
        return $service->create(array_replace([
            'room_id' => $roomId, 'block_type' => 'out_of_order',
            'start_at' => '2027-01-10 01:00:00', 'end_at' => '2027-01-14 00:00:00',
            'notes' => 'Synthetic note not included in lifecycle evidence',
        ], $overrides));
    }

    private function rejectSql(callable $operation, string $sqlState): void
    {
        try {
            DB::transaction($operation);
            $this->fail('Expected database rejection.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, $exception->errorInfo[0]);
        }
    }

    public function test_observed_create_update_noop_future_release_and_terminal_amendment(): void
    {
        [$property, $actor, $service] = $this->fixture();
        $this->travelTo(now()->parse('2027-01-01 12:34:56', 'UTC'));
        $room = $this->makePmsRoom($property);
        $block = $this->createBlock($service, $room->id);
        $initial = $this->history($property->id);
        $this->assertCount(1, $initial);
        $this->assertSame(1, (int) $initial[0]['revision']);
        $this->assertSame($actor->id, $initial[0]['actor_id']);
        $this->assertSame($block->id, $initial[0]['block_id']);
        $this->assertSame('create', $initial[0]['operation']);
        $this->assertNull($initial[0]['before_state']);
        $this->assertSame([
            'room_id' => $room->id, 'block_type' => 'out_of_order', 'status' => 'active',
            'reason' => null, 'start_at' => '2027-01-10 01:00:00', 'end_at' => '2027-01-14 00:00:00',
            'released_at' => null, 'released_by' => null,
        ], $initial[0]['after_state']);
        $this->assertSame('2027-01-01 12:34:56+00:00',
            (new \DateTimeImmutable($initial[0]['recorded_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'));

        $this->travel(1)->minutes();
        $service->update($block->id, ['notes' => 'Changed note']);
        $this->assertSame('Changed note', $block->fresh()->notes);
        $service->update($block->id, ['block_type' => 'out_of_order']);
        $this->assertSame($initial, $this->history($property->id));
        $room2 = $this->makePmsRoom($property);
        $service->update($block->id, ['room_id' => $room2->id, 'reason' => 'maintenance', 'end_at' => null]);
        $service->release($block->id);
        $service->update($block->id, ['end_at' => '2027-01-15 00:00:00']);

        $h = $this->history($property->id);
        $this->assertSame([1, 2, 3, 4], array_map(fn ($r) => (int) $r['revision'], $h));
        $this->assertSame(['create', 'update', 'release', 'update'], array_column($h, 'operation'));
        $this->assertSame($initial[0], $h[0]);
        foreach ([1, 2, 3] as $i) {
            $this->assertSame($h[$i - 1]['after_state'], $h[$i]['before_state']);
            $this->assertSame($actor->id, $h[$i]['actor_id']);
        }
        $this->assertSame($room2->id, $h[1]['after_state']['room_id']);
        $this->assertNull($h[1]['after_state']['end_at']);
        $this->assertSame('released', $h[2]['after_state']['status']);
        $this->assertSame('2027-01-01 12:35:56', $h[2]['after_state']['released_at']);
        $this->assertSame($actor->id, $h[2]['after_state']['released_by']);
        $this->assertSame('2027-01-15 00:00:00', $h[3]['after_state']['end_at']);
        $this->assertSame('released', $h[3]['after_state']['status']);
        $this->assertArrayNotHasKey('notes', $h[3]['after_state']);
        $this->assertSame('released', $block->fresh()->status->value);
    }

    public function test_bulk_expiry_exact_cutoff_order_scope_and_legacy_first_observation(): void
    {
        [$property, $actor, $service] = $this->fixture();
        $this->travelTo(now()->parse('2027-01-01 12:00:00', 'UTC'));
        $make = fn ($overrides) => $this->makePmsRoomBlock($this->makePmsRoom($property),
            array_replace(['start_at' => '2026-12-30 00:00:00', 'end_at' => '2027-01-01 12:00:00'], $overrides));
        $a = $make([]);
        $b = $make(['end_at' => '2026-12-31 00:00:00']);
        $open = $make(['end_at' => null]);
        $partial = $make(['status' => 'partially_used']);
        $future = $make(['end_at' => '2027-01-01 12:00:01']);
        $foreignProperty = $this->createProperty($this->createCompany());
        $foreign = $this->makePmsRoomBlock($this->makePmsRoom($foreignProperty), [
            'start_at' => '2026-12-30 00:00:00', 'end_at' => '2027-01-01 12:00:00']);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        $this->assertSame([], $this->history($property->id));
        $this->assertSame(2, $service->expireOverdue());
        $h = $this->history($property->id);
        $ids = [$a->id, $b->id];
        sort($ids, SORT_STRING);
        $this->assertSame($ids, array_column($h, 'block_id'));
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['revision'], $h));
        foreach ($h as $r) {
            $this->assertSame('expire_overdue', $r['operation']);
            $this->assertSame('active', $r['before_state']['status']);
            $this->assertSame(array_replace($r['before_state'], ['status' => 'expired']), $r['after_state']);
            $this->assertNull($r['after_state']['released_at']);
        }
        $this->assertSame('active', $open->fresh()->status->value);
        $this->assertSame('active', $future->fresh()->status->value);
        $this->assertSame('active', $foreign->fresh()->status->value);
        $this->assertSame('partially_used', $partial->fresh()->status->value);
        $this->assertSame([], $this->history($foreignProperty->id));
        $this->assertSame(0, $service->expireOverdue());
        $this->assertSame($h, $this->history($property->id));
        $service->expire($partial->id);
        $service->expire($future->id);
        $h = $this->history($property->id);
        $this->assertSame('expire', $h[2]['operation']);
        $this->assertSame('partially_used', $h[2]['before_state']['status']);
        $this->assertSame('expire', $h[3]['operation']);
        $this->assertSame('2027-01-01 12:00:01', $h[3]['after_state']['end_at']);
        $this->assertNull($h[3]['after_state']['released_at']);
    }

    public function test_denials_and_atomic_rollback_leave_original_observations_unchanged(): void
    {
        [$property, $actor, $service] = $this->fixture();
        $block = $this->createBlock($service, $this->makePmsRoom($property)->id);
        $foreign = $this->makePmsRoomBlock($this->makePmsRoom($this->createProperty($this->createCompany())));
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        $h = $this->history($property->id);
        try {
            $service->release($foreign->id);
            $this->fail('Expected foreign scope denial.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        try {
            $service->delete($block->id);
            $this->fail('Expected retained deletion denial.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        try {
            $service->update($block->id, ['end_at' => '2026-01-01 00:00:00']);
            $this->fail('Expected invalid interval denial.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame($h, $this->history($property->id));

        DB::beginTransaction();
        try {
            $service->release($block->id);
            $this->assertCount(2, $this->history($property->id));
        } finally {
            DB::rollBack();
        }
        $this->assertSame('active', $block->fresh()->status->value);
        $this->assertSame($h, $this->history($property->id));

        // An observation insert failure must fail the entire domain mutation.
        DB::statement("ALTER TABLE pms_room_block_changes ADD CONSTRAINT test_fail_observation CHECK (operation <> 'release')");
        $this->rejectSql(fn () => $service->release($block->id), '23514');
        $this->assertSame('active', $block->fresh()->status->value);
        $this->assertSame($h, $this->history($property->id));
        DB::statement('ALTER TABLE pms_room_block_changes DROP CONSTRAINT test_fail_observation');
        $service->release($block->id);
        $this->assertSame(2, (int) $this->history($property->id)[1]['revision']);
    }

    public function test_bulk_second_observation_failure_is_atomic_and_property_sequences_are_independent(): void
    {
        [$property, $actor, $service] = $this->fixture();
        $at = ['start_at' => '2026-01-01 00:00:00', 'end_at' => '2026-01-02 00:00:00'];
        $one = $this->makePmsRoomBlock($this->makePmsRoom($property), $at);
        $two = $this->makePmsRoomBlock($this->makePmsRoom($property), $at);
        DB::statement('ALTER TABLE pms_room_block_changes ADD CONSTRAINT test_second_observation CHECK (revision <> 2)');
        $this->rejectSql(fn () => $service->expireOverdue(), '23514');
        $this->assertSame([], $this->history($property->id));
        $this->assertSame('active', $one->fresh()->status->value);
        $this->assertSame('active', $two->fresh()->status->value);
        DB::statement('ALTER TABLE pms_room_block_changes DROP CONSTRAINT test_second_observation');
        $this->assertSame(2, $service->expireOverdue());
        $h = $this->history($property->id);
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['revision'], $h));

        [$foreign, $foreignActor, $foreignService] = $this->fixture();
        $other = $this->createBlock($foreignService, $this->makePmsRoom($foreign)->id);
        $foreignHistory = $this->history($foreign->id);
        $this->assertCount(1, $foreignHistory);
        $this->assertSame(1, (int) $foreignHistory[0]['revision']);
        $this->assertSame($foreignActor->id, $foreignHistory[0]['actor_id']);
        $this->assertSame($other->id, $foreignHistory[0]['block_id']);
        $this->assertSame($h, $this->history($property->id));

        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        DB::table('property_user')->where('property_id', $property->id)->where('user_id', $actor->id)
            ->update(['status' => 'inactive']);
        try {
            $service->update($one->id, ['reason' => 'cleaning']);
            $this->fail('Expected inactive membership denial.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($h, $this->history($property->id));
    }

    public function test_database_protects_retention_scope_and_migration_rollback(): void
    {
        // Empty rollback/reapply must work inside the isolated test transaction.
        $migration = require base_path('Modules/Operations/PMS/database/migrations/2026_12_27_000002_create_pms_room_block_changes.php');
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable(self::TABLE));
        $migration->up();

        [$property, $actor, $service] = $this->fixture();
        $block = $this->createBlock($service, $this->makePmsRoom($property)->id);
        $h = $this->history($property->id);
        $this->rejectSql(fn () => DB::table(self::TABLE)->where('block_id', $block->id)->update(['operation' => 'expire']), '23514');
        $this->rejectSql(fn () => DB::table(self::TABLE)->where('block_id', $block->id)->delete(), '23514');
        $this->rejectSql(fn () => DB::statement('TRUNCATE TABLE pms_room_block_changes'), '23514');
        $foreign = $this->createProperty($this->createCompany());
        $raw = (array) DB::table(self::TABLE)->where('block_id', $block->id)->first();
        $this->rejectSql(fn () => DB::table(self::TABLE)->insert(array_replace($raw, ['property_id' => $foreign->id])), '23503');
        $this->rejectSql(fn () => DB::table(self::TABLE)->insert(array_replace($raw, ['revision' => 0])), '23514');
        $this->rejectSql(fn () => DB::table(self::TABLE)->insert(array_replace($raw, ['revision' => 2, 'operation' => 'update'])), '23514');
        $this->rejectSql(fn () => DB::table('room_blocks')->where('id', $block->id)->delete(), '23503');
        try {
            DB::transaction(fn () => $migration->down());
            $this->fail('Expected nonempty downgrade refusal.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cannot discard retained PMS room-block observations.', $e->getMessage());
        }
        $this->assertSame($h, $this->history($property->id));
    }
}
