<?php

namespace Tests\Postgres\Operations\PMS;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\Authentication\Services\SessionRevocationService;
use Modules\Operations\PMS\Repositories\GuestRepository;
use Modules\Operations\PMS\Repositories\ReservationRepository;
use Modules\Operations\PMS\Repositories\RoomBlockRepository;
use Modules\Operations\PMS\Services\ReservationService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

class PmsP01C2RepositoryAuthorityTest extends PostgresTestCase
{
    use CreatesPmsData, RefreshDatabase;

    protected function tearDown(): void
    {
        app(CurrentPropertyService::class)->clear();
        parent::tearDown();
    }

    public function test_legacy_repository_mutations_cannot_bypass_the_owner_service(): void
    {
        $property = $this->createProperty($this->createCompany());
        $actor = $this->createPropertyAdmin($property);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);

        $guest = $this->makePmsGuest($property);
        $reservation = $this->makePmsReservation($property, $guest);
        $room = $this->makePmsRoom($property);
        $block = app(\Modules\Operations\PMS\Services\RoomBlockService::class)->create([
            'room_id' => $room->id, 'block_type' => 'out_of_order',
            'start_at' => '2027-03-01 10:00:00', 'end_at' => '2027-03-02 10:00:00',
        ]);
        $guests = app(GuestRepository::class);
        $reservations = app(ReservationRepository::class);
        $blocks = app(RoomBlockRepository::class);
        $snapshot = fn () => collect(['guests', 'reservations', 'reservation_guests', 'room_blocks', 'audit_logs', 'activity_logs'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
        $before = $snapshot();
        foreach ([
            fn () => $guests->create(['property_id' => $property->id]),
            fn () => $guests->update($guest->id, ['full_name' => 'bypass']),
            fn () => $guests->delete($guest->id),
            fn () => $reservations->create(['property_id' => $property->id]),
            fn () => $reservations->update($reservation->id, ['status' => 'confirmed']),
            fn () => $reservations->delete($reservation->id),
            fn () => $blocks->create(['property_id' => $property->id]),
            fn () => $blocks->update($block->id, ['status' => 'released']),
            fn () => $blocks->expireOverdue(),
        ] as $action) {
            $this->assertDenied($action, 409);
            $this->assertSame($before, $snapshot());
        }
    }

    public function test_revoked_epoch_is_not_refreshed_into_new_mutation_authority(): void
    {
        $property = $this->createProperty($this->createCompany());
        $actor = $this->createPropertyAdmin($property);
        $this->actingAs($actor);
        app(CurrentPropertyService::class)->setId($property->id);
        $guest = $this->makePmsGuest($property);
        $service = app(ReservationService::class);
        $data = [
            'primary_guest_id' => $guest->id, 'arrival_date' => '2027-03-01',
            'departure_date' => '2027-03-02', 'reserved_room_type' => 'standard',
        ];
        app(SessionRevocationService::class)->revokeAll($actor, 'LOGOUT_ALL');
        $this->assertSame((int) $actor->auth_epoch + 1, (int) $actor->fresh()->auth_epoch);
        $this->assertDenied(fn () => $service->create($data), 403);
        $this->assertDatabaseMissing('reservations', ['property_id' => $property->id]);
        // A newly established actor context, never the stale authenticated object.
        $this->actingAs($actor->fresh());
        $reservation = $service->create($data);
        $this->assertSame($property->id, $reservation->property_id);
        $this->assertSame('tentative', $reservation->status->value);
    }

    private function assertDenied(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('Expected mutation denial.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
