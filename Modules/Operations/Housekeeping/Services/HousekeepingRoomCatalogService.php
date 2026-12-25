<?php

namespace Modules\Operations\Housekeeping\Services;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Foundation\User\Models\User;
use Modules\Operations\Housekeeping\Enums\RoomTypeEnum;
use Modules\Operations\Housekeeping\Models\Room;

/** Owner-only catalogue mutation/history and non-binding dated certification. No PMS commitment authority. */
class HousekeepingRoomCatalogService
{
    public const UNKNOWN = 'CATALOG_UNKNOWN';

    public const CERTIFIED = 'CATALOG_CERTIFIED_NON_BINDING';

    private const CREATE_KEYS = ['property_id', 'room_number', 'room_name', 'room_type', 'zone_id', 'floor', 'building', 'is_active', 'notes', 'cleanliness_status', 'occupancy_status'];

    private const UPDATE_KEYS = ['room_number', 'room_name', 'room_type', 'zone_id', 'floor', 'building', 'is_active', 'notes'];

    public function __construct(private HousekeepingCatalogAuthority $authority) {}

    public function create(array $data): Room
    {
        return $this->underGate('housekeeping.room.create', function (User $actor, string $propertyId) use ($data): Room {
            abort_if(array_diff(array_keys($data), self::CREATE_KEYS) !== [], 422);
            abort_unless(($data['property_id'] ?? null) === $propertyId, 403);
            $this->validateFields($propertyId, $data, true);
            $room = Room::create($data + ['created_by' => $actor->id, 'updated_by' => $actor->id])->fresh();
            $this->recordChange($actor, $propertyId, $room->id, 'created', null, $this->state($room->getAttributes()));

            return $room;
        });
    }

    public function update(string $id, array $data): Room
    {
        return $this->underGate('housekeeping.room.edit', function (User $actor, string $propertyId) use ($id, $data): Room {
            abort_if(array_diff(array_keys($data), self::UPDATE_KEYS) !== [], 422);
            $room = $this->lockRoom($propertyId, $id);
            $this->validateFields($propertyId, $data, false);
            $before = $this->state($room->getAttributes());
            $room->update($data + ['updated_by' => $actor->id]);
            $room->refresh();
            $after = $this->state($room->getAttributes());
            if ($before !== $after) {
                $this->recordChange($actor, $propertyId, $room->id, 'amended', $before, $after);
            }

            return $room;
        });
    }

    public function delete(string $id): bool
    {
        return $this->underGate('housekeeping.room.delete', function (User $actor, string $propertyId) use ($id): bool {
            $room = $this->lockRoom($propertyId, $id);
            $before = $this->state($room->getAttributes());
            abort_unless($room->delete(), 409);
            $after = $this->state($room->getAttributes());
            $this->recordChange($actor, $propertyId, $room->id, 'retired', $before, $after);

            return true;
        });
    }

    /** A preflight of present rows; not a certificate or a sellability result. */
    public function inspect(): array
    {
        return $this->underGate('housekeeping.room.view', function (User $actor, string $propertyId, object $property): array {
            $snapshot = $this->capture($propertyId, $property);

            return ['state' => self::UNKNOWN, 'reason' => 'NON_BINDING_PREFLIGHT', ...$snapshot];
        });
    }

    /**
     * Internal owner certification of the exact observed catalogue for explicit local dates.
     * No HTTP route, seeder, automatic horizon, historical fabrication, or commitment grant.
     */
    public function certify(string $from, string $until, int $expectedRevision, string $expectedDigest): array
    {
        return $this->underGate('housekeeping.room.edit', function (User $actor, string $propertyId, object $property) use ($from, $until, $expectedRevision, $expectedDigest): array {
            $this->authority->require('housekeeping.room.view');
            $this->assertRange($from, $until);
            $this->assertTimezone($property->timezone);
            $snapshot = $this->capture($propertyId, $property);
            abort_unless($snapshot['revision'] === $expectedRevision && hash_equals($snapshot['source_digest'], $expectedDigest), 409, 'Catalogue evidence changed. Refresh before certification.');
            abort_unless($snapshot['known_types'] && $snapshot['rooms'] !== [], 409, 'Unknown or empty catalogue cannot certify room capacity.');
            // Exact idempotent replay still requires current authority and identical live source.
            $existing = DB::table('housekeeping_catalog_certifications')->where('property_id', $propertyId)
                ->where('revision', $expectedRevision)->where('valid_from', $from)->where('valid_until_exclusive', $until)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->source_digest, $expectedDigest) && $this->snapshotMatches($existing, $snapshot['rooms']), 409);

                return $this->envelope($existing);
            }
            abort_if($from < CarbonImmutable::now($property->timezone)->toDateString(), 422, 'Certification must not fabricate past coverage.');
            $overlap = DB::table('housekeeping_catalog_certifications')->where('property_id', $propertyId)
                ->where('revision', $expectedRevision)->where('valid_from', '<', $until)->where('valid_until_exclusive', '>', $from)->exists();
            abort_if($overlap, 409, 'Overlapping certification for this catalogue revision.');
            $rooms = [];
            $typeIds = DB::table('housekeeping_catalog_room_types')->where('property_id', $propertyId)->pluck('id', 'type_code')->all();
            foreach ($snapshot['rooms'] as $room) {
                $mappedId = $typeIds[$room['room_type']] ?? null;
                if ($mappedId === null) {
                    $typeId = (string) Str::ulid();
                    DB::table('housekeeping_catalog_room_types')->insert(['id' => $typeId, 'property_id' => $propertyId,
                        'type_code' => $room['room_type'], 'recorded_at' => now()->utc()]);
                    $typeIds[$room['room_type']] = $typeId;
                } else {
                    $typeId = $mappedId;
                }
                $rooms[] = ['room_id' => $room['room_id'], 'room_type_id' => $typeId, 'room_type' => $room['room_type']];
            }
            $id = (string) Str::ulid();
            DB::table('housekeeping_catalog_certifications')->insert(['id' => $id, 'property_id' => $propertyId,
                'revision' => $expectedRevision, 'valid_from' => $from, 'valid_until_exclusive' => $until,
                'timezone' => $property->timezone, 'source_digest' => $expectedDigest,
                'snapshot' => json_encode($rooms, JSON_THROW_ON_ERROR), 'actor_id' => $actor->id, 'recorded_at' => now()->utc()]);

            return $this->envelope(DB::table('housekeeping_catalog_certifications')->where('property_id', $propertyId)->where('id', $id)->firstOrFail());
        });
    }

    /** Read-only non-binding dated catalogue preview; never indicates commercial sellability. */
    public function project(string $from, string $until): array
    {
        return $this->underGate('housekeeping.room.view', function (User $actor, string $propertyId, object $property) use ($from, $until): array {
            $this->assertRange($from, $until);
            $snapshot = $this->capture($propertyId, $property);
            $unknown = ['state' => self::UNKNOWN, 'property_id' => $propertyId, 'revision' => $snapshot['revision'],
                'reason' => 'CATALOG_CERTIFICATION_MISSING_STALE_OR_INCOMPLETE', 'rooms' => []];
            if (! $snapshot['known_types'] || ! $this->validTimezone($property->timezone)) {
                return $unknown;
            }
            $certificates = DB::table('housekeeping_catalog_certifications')->where('property_id', $propertyId)
                ->where('revision', $snapshot['revision'])->where('valid_from', '<=', $from)->where('valid_until_exclusive', '>=', $until)->get();
            if ($certificates->count() !== 1 || ! hash_equals($certificates->first()->source_digest, $snapshot['source_digest'])
                || $certificates->first()->timezone !== $property->timezone) {
                return $unknown;
            }

            $certificate = $certificates->first();
            if (! $this->snapshotMatches($certificate, $snapshot['rooms'])) {
                return $unknown;
            }

            return $this->envelope($certificate);
        });
    }

    /** Retained owner certification metadata, not authoritative current or historic availability. */
    public function history(): array
    {
        return $this->underGate('housekeeping.room.view', fn (User $actor, string $propertyId): array => DB::table('housekeeping_catalog_certifications')
            ->where('property_id', $propertyId)->orderByDesc('recorded_at')->orderByDesc('id')->limit(50)
            ->get(['id', 'revision', 'valid_from', 'valid_until_exclusive', 'timezone', 'source_digest', 'recorded_at'])->map(fn ($row) => (array) $row)->all());
    }

    /** Retrieve a retained, explicitly dated snapshot without implying present validity. */
    public function retainedCertificate(string $id): array
    {
        return $this->underGate('housekeeping.room.view', function (User $actor, string $propertyId) use ($id): array {
            $certificate = DB::table('housekeeping_catalog_certifications')->where('property_id', $propertyId)->where('id', $id)->first();
            abort_unless($certificate !== null, 404);
            $evidence = $this->envelope($certificate);
            $evidence['state'] = 'CATALOG_RETAINED_EVIDENCE';

            return $evidence;
        });
    }

    /** Retained revisions, observed at write time; not retroactive effective-date evidence. */
    public function changes(): array
    {
        return $this->underGate('housekeeping.room.view', fn (User $actor, string $propertyId): array => DB::table('housekeeping_catalog_changes')
            ->where('property_id', $propertyId)->orderByDesc('revision')->limit(50)->get()->map(fn ($row) => (array) $row)->all());
    }

    private function snapshotMatches(object $certificate, array $rooms): bool
    {
        try {
            $certified = json_decode($certificate->snapshot, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! is_array($certified) || ! array_is_list($certified) || count($certified) !== count($rooms)) {
            return false;
        }
        $typeCodes = DB::table('housekeeping_catalog_room_types')->where('property_id', $certificate->property_id)->pluck('type_code', 'id')->all();
        foreach ($rooms as $i => $room) {
            $entry = $certified[$i];
            if (! is_array($entry) || ($entry['room_id'] ?? null) !== $room['room_id']
                || ($entry['room_type'] ?? null) !== $room['room_type']
                || ! is_string($entry['room_type_id'] ?? null)
                || ($typeCodes[$entry['room_type_id']] ?? null) !== $room['room_type']) {
                return false;
            }
        }

        return true;
    }

    private function underGate(string $permission, callable $effect): mixed
    {
        [, $propertyId] = $this->authority->require($permission);

        return DB::transaction(function () use ($permission, $propertyId, $effect): mixed {
            $property = DB::table('properties')->where('id', $propertyId)->lockForUpdate()->first();
            abort_unless($property !== null, 403);
            [$actor, $currentPropertyId] = $this->authority->require($permission);
            abort_unless($currentPropertyId === $propertyId, 403);

            return $effect($actor, $propertyId, $property);
        });
    }

    private function lockRoom(string $propertyId, string $id): Room
    {
        return Room::query()->where('property_id', $propertyId)->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function validateFields(string $propertyId, array $data, bool $create): void
    {
        if ($create || array_key_exists('room_number', $data)) {
            abort_unless(is_string($data['room_number'] ?? null) && trim($data['room_number']) !== '' && mb_strlen($data['room_number']) <= 20, 422);
        }
        if (array_key_exists('is_active', $data)) {
            abort_unless(in_array($data['is_active'], [true, false, 0, 1, '0', '1'], true), 422);
        }
        if ($create || array_key_exists('room_type', $data)) {
            abort_unless(is_string($data['room_type'] ?? null) && RoomTypeEnum::tryFrom($data['room_type']) !== null, 422);
        }
        if (isset($data['zone_id'])) {
            abort_unless(is_string($data['zone_id']), 422);
            abort_unless(DB::table('zones')->where('id', $data['zone_id'])->where('property_id', $propertyId)->whereNull('deleted_at')->exists(), 422);
        }
    }

    private function revision(string $propertyId): int
    {
        return (int) DB::table('housekeeping_catalog_changes')->where('property_id', $propertyId)->max('revision');
    }

    private function recordChange(User $actor, string $propertyId, string $roomId, string $kind, ?array $before, array $after): void
    {
        DB::table('housekeeping_catalog_changes')->insert(['property_id' => $propertyId,
            'revision' => $this->revision($propertyId) + 1, 'room_id' => $roomId, 'change_kind' => $kind,
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR), 'actor_id' => $actor->id, 'recorded_at' => now()->utc()]);
    }

    private function capture(string $propertyId, object $property): array
    {
        $all = DB::table('rooms')->where('property_id', $propertyId)->orderBy('id')->get(['id', 'room_number', 'room_type', 'is_active', 'deleted_at'])
            ->map(fn ($row) => $this->state((array) $row))->all();
        $rooms = [];
        $known = true;
        foreach ($all as $row) {
            if (! $row['is_active'] || $row['deleted_at'] !== null) {
                continue;
            }
            if (RoomTypeEnum::tryFrom($row['room_type']) === null) {
                $known = false;
            }
            $rooms[] = ['room_id' => $row['room_id'], 'room_type' => $row['room_type']];
        }

        return ['property_id' => $propertyId, 'revision' => $this->revision($propertyId), 'timezone' => $property->timezone,
            'source_digest' => hash('sha256', json_encode([$propertyId, $property->timezone, $all], JSON_THROW_ON_ERROR)),
            'rooms' => $rooms, 'known_types' => $known];
    }

    private function state(array $row): array
    {
        return ['room_id' => (string) $row['id'], 'room_number' => (string) $row['room_number'], 'room_type' => (string) $row['room_type'],
            'is_active' => in_array($row['is_active'], [true, 1, '1', 't', 'true'], true), 'deleted_at' => $row['deleted_at'] ?? null];
    }

    private function assertRange(string $from, string $until): void
    {
        foreach ([$from, $until] as $date) {
            abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)), 422);
        }
        abort_unless($from < $until, 422);
    }

    private function validTimezone(mixed $zone): bool
    {
        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    private function assertTimezone(mixed $zone): void
    {
        abort_unless($this->validTimezone($zone), 409, 'Property timezone is unknown.');
    }

    private function envelope(object $certificate): array
    {
        return ['state' => self::CERTIFIED, 'property_id' => $certificate->property_id, 'certificate_id' => $certificate->id,
            'revision' => (int) $certificate->revision, 'valid_from' => $certificate->valid_from,
            'valid_until_exclusive' => $certificate->valid_until_exclusive, 'timezone' => $certificate->timezone,
            'source_digest' => $certificate->source_digest, 'rooms' => json_decode($certificate->snapshot, true, 512, JSON_THROW_ON_ERROR)];
    }
}
