<?php

namespace Tests\Postgres\Operations\Engineering;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\Authorization\Services\SensitiveActionConfirmationService;
use Modules\Operations\Engineering\Services\EngineeringAvailabilityEvidenceService as Evidence;
use Modules\Operations\Engineering\Services\EngineeringRoomAvailabilityBlockService as Blocks;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Postgres\Operations\Engineering\Concerns\CreatesEngineeringRoomAvailabilityData;
use Tests\PostgresTestCase;

class EngineeringAvailabilityEvidenceTest extends PostgresTestCase
{
    use CreatesEngineeringRoomAvailabilityData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-07-08 09:00:00', 'UTC'));
        $this->setUpEngineeringRoomAvailabilityFixture();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function certificate(Evidence $e, string $from, string $until): string
    {
        $preview = $e->inspect($this->engineeringActor);
        $this->assertTrue($preview['valid_source']);
        return $e->certify($this->engineeringActor, $from, $until, $preview['revision'], $preview['source_digest']);
    }

    private function rejects(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected denial '.$status);
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_actual_block_release_replay_and_current_nonbinding_projection(): void
    {
        $e = app(Evidence::class);
        $s = app(Blocks::class);
        $actor = $this->engineeringActor;
        $room = $this->room($this->property, '1601');
        $other = $this->room($this->property, '1602');
        $foreign = $this->room($this->otherProperty, '1603');
        $from = '2026-07-09T00:00:00Z';
        $until = '2026-07-10T00:00:00Z';
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $room, $from, $until)['state']);
        $id = $this->certificate($e, $from, $until);
        $this->assertSame($id, $this->certificate($e, $from, $until));
        $this->assertSame(Evidence::CLEAR, $e->project($actor, $room, $from, $until)['state']);
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $foreign, $from, $until)['state']);
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $room, $from, '2026-07-11T00:00:00Z')['state']);
        $block = $s->block($actor, $room, 'Actual repair', null, null, 'evidence-block');
        $this->assertSame($block->id, $s->block($actor, $room, 'Actual repair', null, null, 'evidence-block')->id);
        $this->assertSame(1, $e->inspect($actor)['revision']);
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $room, $from, $until)['state']);
        $id2 = $this->certificate($e, $from, $until);
        $this->assertNotSame($id, $id2);
        $this->assertSame(Evidence::BLOCKED, $e->project($actor, $room, $from, $until)['state']);
        $this->assertSame(Evidence::CLEAR, $e->project($actor, $other, $from, $until)['state']);
        Carbon::setTestNow(Carbon::parse('2026-07-09 00:00:00', 'UTC'));
        $hash = $s->releaseEvidenceHash($block, 'Verified actual release', 'bound');
        app(SensitiveActionConfirmationService::class)->confirm($actor, Blocks::RELEASE_INTENT, 'password', $this->property->company_id, $this->property->id, $hash);
        $s->release($actor, $block->id, 'Verified actual release', 'bound');
        $this->assertSame(2, $e->inspect($actor)['revision']);
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $room, $from, $until)['state']);
        $this->certificate($e, $from, $until);
        $this->assertSame(Evidence::CLEAR, $e->project($actor, $room, $from, $until)['state']);
        $changes = DB::table('engineering_availability_changes')->where('property_id', $this->property->id)->orderBy('revision')->get();
        $this->assertCount(2, $changes);
        $this->assertNull($changes[0]->before_state);
        $this->assertSame('ACTIVE', json_decode($changes[1]->before_state, true)['block_status']);
        $this->assertSame('RELEASED', json_decode($changes[1]->after_state, true)['block_status']);
        $this->assertSame(3, DB::table('engineering_availability_certifications')->count());
        $migration = require base_path('Modules/Operations/Engineering/database/migrations/2026_12_26_000002_create_engineering_availability_evidence_tables.php');
        try {
            $migration->down();
            $this->fail('Retained evidence must not be dropped.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Cannot discard retained', $error->getMessage());
        }
        $this->assertSame(2, DB::table('engineering_availability_changes')->count());
    }

    public function test_actual_release_on_retained_active_room_preserves_existing_authority(): void
    {
        $s = app(Blocks::class);
        $actor = $this->engineeringActor;
        $room = $this->room($this->property, '1604');
        $block = $s->block($actor, $room, 'Existing technical block', null, null, 'retained-room');
        DB::table('rooms')->where('id', $room)->update(['deleted_at' => now()]);
        $hash = $s->releaseEvidenceHash($block, 'Actual release', 'retained-release');
        app(SensitiveActionConfirmationService::class)->confirm($actor, Blocks::RELEASE_INTENT, 'password', $this->property->company_id, $this->property->id, $hash);
        $released = $s->release($actor, $block->id, 'Actual release', 'retained-release');
        $this->assertSame('RELEASED', $released->block_status->value);
        $this->assertSame(2, DB::table('engineering_availability_changes')->count());
        $this->expectException(\DomainException::class);
        $s->block($actor, $room, 'No new block on retired room', null, null, 'denied-retired');
    }

    public function test_scope_stale_invalid_source_and_bounds_fail_closed(): void
    {
        $e = app(Evidence::class);
        $s = app(Blocks::class);
        $actor = $this->engineeringActor;
        $room = $this->room($this->property, '1701');
        $from = '2026-07-09T00:00:00Z';
        $until = '2026-07-10T00:00:00Z';
        $before = $e->inspect($actor);
        $this->rejects(403, fn () => $e->inspect($this->frontDeskActor));
        $this->rejects(422, fn () => $e->certify($actor, '2026-07-09', $until, $before['revision'], $before['source_digest']));
        $this->rejects(422, fn () => $e->certify($actor, '2026-07-07T00:00:00Z', $until, $before['revision'], $before['source_digest']));
        $this->certificate($e, $from, $until);
        $this->rejects(409, fn () => $e->certify($actor, $from, '2026-07-11T00:00:00Z', $before['revision'], $before['source_digest']));
        DB::table('rooms')->where('id', $room)->update(['room_type' => 'deluxe']);
        // Change to a genuinely different value.
        DB::table('rooms')->where('id', $room)->update(['room_type' => 'standard']);
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $room, $from, $until)['state']);
        $this->rejects(409, fn () => $e->certify($actor, $from, $until, $before['revision'], $before['source_digest']));
        $block = $s->block($actor, $room, 'Actual block', null, null, 'invalid-source');
        DB::table('engineering_room_availability_blocks')->where('id', $block->id)->update(['started_at' => '2030-01-01 00:00:00']);
        $this->assertFalse($e->inspect($actor)['valid_source']);
        $this->assertSame(Evidence::UNKNOWN, $e->project($actor, $room, $from, $until)['state']);
        DB::table('users')->where('id', $actor->id)->increment('auth_epoch');
        $this->rejects(403, fn () => $e->inspect($actor));
        $actor = $actor->fresh();
        DB::table('property_user')->where('user_id', $actor->id)->where('property_id', $this->property->id)->update(['status' => 'inactive']);
        $this->rejects(403, fn () => $e->inspect($actor));
        $this->rejects(403, fn () => $s->block($actor, $room, 'Denied', null, null, 'denied'));
        $this->assertSame(1, DB::table('engineering_availability_changes')->count());
    }
}
