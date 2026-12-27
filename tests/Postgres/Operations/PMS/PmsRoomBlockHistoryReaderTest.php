<?php

namespace Tests\Postgres\Operations\PMS;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Operations\PMS\Services\RoomBlockHistoryService;
use Modules\Operations\PMS\Services\RoomBlockService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

class PmsRoomBlockHistoryReaderTest extends PostgresTestCase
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

        return [$property, $actor, $room, app(RoomBlockService::class), app(RoomBlockHistoryService::class)];
    }

    private function block($service, $room)
    {
        return $service->create([
            'room_id' => $room->id, 'block_type' => 'out_of_order', 'reason' => 'maintenance',
            'start_at' => '2027-01-10 00:00:00', 'end_at' => '2027-01-14 00:00:00',
            'notes' => 'private synthetic note',
        ]);
    }

    private function historyRows(string $propertyId): array
    {
        return DB::table('pms_room_block_changes')->where('property_id', $propertyId)->orderBy('revision')->get()->all();
    }

    public function test_read_observed_chain_with_interleaved_property_revisions_and_no_side_effects(): void
    {
        [$property, $actor, $room, $service, $reader] = $this->fixture();
        $block = $this->block($service, $room);
        $other = $this->block($service, $this->makePmsRoom($property));
        $service->update($block->id, ['reason' => 'cleaning']);
        $service->release($block->id);
        $service->update($block->id, ['notes' => 'new private note']);
        $before = $this->historyRows($property->id);
        $source = (array) DB::table('room_blocks')->where('id', $block->id)->first();
        $result = $reader->read($block->id);
        $h = $result['history'];
        $this->assertSame($block->id, $result['block']->id);
        $this->assertSame('released', $result['block']->status->value);
        $this->assertSame('observed_consistent', $h['status']);
        $this->assertFalse($h['historical_completeness_verified']);
        $this->assertSame([], $h['issues']);
        $this->assertSame(['1', '3', '4'], array_column($h['entries'], 'revision'));
        $this->assertSame(['create', 'update', 'release'], array_column($h['entries'], 'operation'));
        $this->assertNull($h['entries'][0]['before']);
        $this->assertSame($h['entries'][0]['after'], $h['entries'][1]['before']);
        $this->assertSame($h['entries'][1]['after'], $h['entries'][2]['before']);
        $this->assertSame('cleaning', $h['entries'][1]['after']['reason']);
        $this->assertSame($actor->id, $h['entries'][2]['actor_id']);
        $this->assertStringEndsWith('+00:00', $h['entries'][2]['recorded_at']);
        $json = json_encode($h, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('private', $json);
        $this->assertStringNotContainsString($other->id, $json);
        $this->assertStringNotContainsString($actor->email, $json);
        $this->assertEquals($before, $this->historyRows($property->id));
        $this->assertSame($source, (array) DB::table('room_blocks')->where('id', $block->id)->first());
    }

    public function test_legacy_origin_current_mismatch_and_broken_chain_are_not_certified(): void
    {
        [$property, , $room, $service, $reader] = $this->fixture();
        $legacy = $this->makePmsRoomBlock($room, ['start_at' => '2027-01-10 00:00:00', 'end_at' => '2027-01-14 00:00:00']);
        $h = $reader->read($legacy->id)['history'];
        $this->assertSame('unobserved', $h['status']);
        $this->assertSame([], $h['entries']);
        $service->expire($legacy->id);
        $h = $reader->read($legacy->id)['history'];
        $this->assertSame('legacy_origin', $h['status']);
        $this->assertSame(['creation_not_observed'], $h['issues']);
        $this->assertFalse($h['historical_completeness_verified']);
        $this->assertSame('active', $h['entries'][0]['before']['status']);

        // Simulate an unobserved mutation in the isolated fixture, not a production writer.
        DB::table('room_blocks')->where('id', $legacy->id)->update(['reason' => 'cleaning']);
        $h = $reader->read($legacy->id)['history'];
        $this->assertSame('inconsistent', $h['status']);
        $this->assertContains('current_state_mismatch', $h['issues']);
        $service->update($legacy->id, ['reason' => 'other']);
        $h = $reader->read($legacy->id)['history'];
        $this->assertSame('inconsistent', $h['status']);
        $this->assertContains('broken_chain', $h['issues']);
        $this->assertNotContains('current_state_mismatch', $h['issues']);
        $this->assertFalse($h['historical_completeness_verified']);
    }

    public function test_scope_and_current_access_are_required_even_without_history(): void
    {
        [$property, $actor, $room, $service, $reader] = $this->fixture();
        $local = $this->block($service, $room);
        $foreign = $this->makePmsRoomBlock($this->makePmsRoom($this->createProperty($this->createCompany())));
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        try {
            $reader->read($foreign->id);
            $this->fail('Expected foreign rejection.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        $this->assertSame('observed_consistent', $reader->read($local->id)['history']['status']);
        $role = DB::table('roles')->where('name', 'property-admin')->value('id');
        $edit = DB::table('permissions')->where('name', 'pms.room-block.edit')->value('id');
        DB::table('role_has_permissions')->where('role_id', $role)->where('permission_id', $edit)->delete();
        $this->assertSame('observed_consistent', $reader->read($local->id)['history']['status']);
        try {
            $service->update($local->id, ['reason' => 'other']);
            $this->fail('Expected view-only actor cannot mutate.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $permission = DB::table('permissions')->where('name', 'pms.room-block.view')->value('id');
        DB::table('role_has_permissions')->where('role_id', $role)->where('permission_id', $permission)->delete();
        try {
            $reader->read($local->id);
            $this->fail('Expected current permission denial.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        app(CurrentPropertyService::class)->clear();
        try {
            $reader->read($local->id);
            $this->fail('Expected missing explicit scope denial.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_current_foreign_room_reference_is_denied_before_detail_or_history_is_returned(): void
    {
        [$property, $actor, $room, $service, $reader] = $this->fixture();
        $observed = $this->block($service, $room);
        $legacy = $this->makePmsRoomBlock($this->makePmsRoom($property));
        $foreign = $this->makePmsRoom($this->createProperty($this->createCompany()));
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        foreach ([$observed, $legacy] as $block) {
            // Legacy schema permits independent property_id and room_id FKs.
            DB::table('room_blocks')->where('id', $block->id)->update(['room_id' => $foreign->id]);
            try {
                $reader->read($block->id);
                $this->fail('Foreign current room must never return a detail model.');
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        }
        // A retained local soft-deleted room remains a valid historical identity.
        DB::table('room_blocks')->where('id', $observed->id)->update(['room_id' => $room->id]);
        DB::table('rooms')->where('id', $room->id)->update(['deleted_at' => now()]);
        $result = $reader->read($observed->id);
        $this->assertSame($observed->id, $result['block']->id);
        $this->assertNull($result['block']->room);
        $this->assertSame('observed_consistent', $result['history']['status']);
    }

    private function appendFixture(string $property, string $block, int $revision, mixed $before, mixed $after, string $actor): void
    {
        DB::table('pms_room_block_changes')->insert([
            'property_id' => $property, 'block_id' => $block, 'revision' => $revision, 'operation' => 'update',
            'before_state' => json_encode($before, JSON_THROW_ON_ERROR), 'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'actor_id' => $actor, 'recorded_at' => '2027-01-01 12:00:00+00:00',
        ]);
    }

    public function test_invalid_and_foreign_history_values_are_withheld_and_property_gap_is_flagged(): void
    {
        [$property, $actor, $room, $service, $reader] = $this->fixture();
        $block = $this->block($service, $room);
        $h = $reader->read($block->id)['history'];
        $s = $h['entries'][0]['after'];
        $this->appendFixture($property->id, $block->id, 3, $s, array_replace($s, ['reason' => 'other']), $actor->id);
        $h = $reader->read($block->id)['history'];
        $this->assertSame('inconsistent', $h['status']);
        $this->assertContains('property_revision_gap', $h['issues']);

        $foreign = $this->makePmsRoom($this->createProperty($this->createCompany()));
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        $other = $this->block($service, $this->makePmsRoom($property));
        $s2 = $reader->read($other->id)['history']['entries'][0]['after'];
        $this->appendFixture($property->id, $other->id, 5, $s2, array_replace($s2, ['room_id' => $foreign->id]), $actor->id);
        $h = $reader->read($other->id)['history'];
        $this->assertSame('inconsistent', $h['status']);
        $this->assertSame(['unscoped_room'], $h['issues']);
        $this->assertSame([], $h['entries']);
        $this->assertStringNotContainsString($foreign->id, json_encode($h, JSON_THROW_ON_ERROR));

        $third = $this->block($service, $this->makePmsRoom($property));
        $s3 = $reader->read($third->id)['history']['entries'][0]['after'];
        $this->appendFixture($property->id, $third->id, 7, $s3, $s3 + ['notes' => 'do not disclose'], $actor->id);
        $h = $reader->read($third->id)['history'];
        $this->assertSame('inconsistent', $h['status']);
        $this->assertSame(['invalid_observation'], $h['issues']);
        $this->assertSame([], $h['entries']);
        $this->assertStringNotContainsString('do not disclose', json_encode($h, JSON_THROW_ON_ERROR));
    }

    public function test_bounded_read_refuses_partial_timeline(): void
    {
        [$property, $actor, $room, $service, $reader] = $this->fixture();
        $block = $this->block($service, $room);
        $s = $reader->read($block->id)['history']['entries'][0]['after'];
        $other = array_replace($s, ['reason' => 'other']);
        $rows = [];
        for ($i = 2; $i <= 501; $i++) {
            $rows[] = [
                'property_id' => $property->id, 'block_id' => $block->id, 'revision' => $i, 'operation' => 'update',
                'before_state' => json_encode($i % 2 === 0 ? $s : $other, JSON_THROW_ON_ERROR),
                'after_state' => json_encode($i % 2 === 0 ? $other : $s, JSON_THROW_ON_ERROR),
                'actor_id' => $actor->id, 'recorded_at' => '2027-01-01 12:00:00+00:00',
            ];
        }
        DB::table('pms_room_block_changes')->insert($rows);
        $h = $reader->read($block->id)['history'];
        $this->assertSame('display_limit', $h['status']);
        $this->assertSame([], $h['entries']);
        $this->assertSame(['display_limit_exceeded'], $h['issues']);
        $this->assertFalse($h['historical_completeness_verified']);
        $this->assertCount(501, $this->historyRows($property->id));
    }
}
