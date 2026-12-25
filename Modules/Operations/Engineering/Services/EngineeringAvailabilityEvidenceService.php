<?php

namespace Modules\Operations\Engineering\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Foundation\User\Models\User;

/** Technical owner evidence only. Explicit UTC bounds are not Property stay dates or sellability. */
class EngineeringAvailabilityEvidenceService
{
    public const UNKNOWN = 'ENGINEERING_EVIDENCE_UNKNOWN';
    public const BLOCKED = 'ENGINEERING_TECHNICALLY_BLOCKED';
    public const CLEAR = 'ENGINEERING_NO_RECORDED_BLOCK_NON_BINDING';

    private const VIEW = EngineeringRoomAvailabilityProjectionService::ENGINEERING_VIEW_PERMISSION;
    private const WRITE = EngineeringRoomAvailabilityBlockService::BLOCK_PERMISSION;

    public function __construct(private EngineeringAvailabilityAuthority $authority) {}

    public function inspect(User $actor): array
    {
        return $this->authority->underGate($actor, self::VIEW, function (User $actor, string $propertyId, object $property): array {
            $source = $this->source($propertyId, $property);

            return ['state' => self::UNKNOWN, 'revision' => $source['revision'], 'source_digest' => $source['digest'], 'valid_source' => $source['valid']];
        });
    }

    public function certify(User $actor, string $from, string $until, int $revision, string $digest): string
    {
        return $this->authority->underGate($actor, self::WRITE, function (User $actor, string $propertyId, object $property) use ($from, $until, $revision, $digest): string {
            $this->authority->require($actor, self::VIEW);
            $this->range($from, $until);
            $source = $this->source($propertyId, $property);
            abort_unless($source['valid'] && $source['revision'] === $revision && hash_equals($source['digest'], $digest), 409, 'Engineering evidence changed or is unknown.');
            $scope = DB::table('engineering_availability_certifications')->where('property_id', $propertyId)->where('revision', $revision)->where('source_digest', $digest);
            $existing = (clone $scope)->where('valid_from', $from)->where('valid_until', $until)->first();
            if ($existing) {
                abort_unless($this->matches($existing, $source), 409);

                return $existing->id;
            }
            abort_if($this->instant($from) < CarbonImmutable::now('UTC')->startOfSecond(), 422, 'Cannot certify past coverage.');
            abort_if($scope->where('valid_from', '<', $until)->where('valid_until', '>', $from)->exists(), 409, 'Overlapping technical certification.');
            $id = (string) Str::ulid();
            DB::table('engineering_availability_certifications')->insert([
                'id' => $id, 'property_id' => $propertyId, 'revision' => $revision,
                'valid_from' => $from, 'valid_until' => $until, 'source_digest' => $digest,
                'snapshot' => json_encode($source['snapshot'], JSON_THROW_ON_ERROR), 'actor_id' => $actor->id,
                'recorded_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:sP'),
            ]);

            return $id;
        });
    }

    public function project(User $actor, string $roomId, string $from, string $until): array
    {
        return $this->authority->underGate($actor, self::VIEW, function (User $actor, string $propertyId, object $property) use ($roomId, $from, $until): array {
            $this->range($from, $until);
            $source = $this->source($propertyId, $property);
            $unknown = ['state' => self::UNKNOWN, 'revision' => $source['revision']];
            if (! $source['valid'] || ! in_array($roomId, $source['snapshot']['eligible_rooms'], true)) {
                return $unknown;
            }
            $certificates = DB::table('engineering_availability_certifications')->where('property_id', $propertyId)
                ->where('revision', $source['revision'])->where('source_digest', $source['digest'])->where('valid_from', '<=', $from)->where('valid_until', '>=', $until)->get();
            if ($certificates->count() !== 1 || ! $this->matches($certificates->first(), $source)) {
                return $unknown;
            }
            $certificate = $certificates->first();
            foreach ($source['snapshot']['blocks'] as $block) {
                if ($block['room_id'] === $roomId && $block['started_at'] < $until && ($block['released_at'] === null || $block['released_at'] > $from)
                    && ($block['released_at'] === null || $block['released_at'] > $block['started_at'])) {
                    return ['state' => self::BLOCKED, 'revision' => $source['revision'], 'certificate_id' => $certificate->id];
                }
            }

            return ['state' => self::CLEAR, 'revision' => $source['revision'], 'certificate_id' => $certificate->id];
        });
    }

    private function matches(object $certificate, array $source): bool
    {
        return hash_equals($certificate->source_digest, $source['digest'])
            && json_decode($certificate->snapshot, true) === $source['snapshot'];
    }

    private function range(string $from, string $until): void
    {
        $a = $this->instant($from);
        $b = $this->instant($until);
        abort_unless($a && $b && $a < $b, 422, 'Explicit increasing UTC instants are required.');
    }

    private function instant(string $value): ?CarbonImmutable
    {
        if (str_starts_with($value, '0000-')) {
            return null;
        }
        try {
            $instant = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, 'UTC');

            return $instant && $instant->format('Y-m-d\TH:i:s\Z') === $value ? $instant : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function storedInstant(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $utc = str_replace(' ', 'T', $value).'Z';

        return $this->instant($utc) ? $utc : null;
    }

    private function source(string $propertyId, object $property): array
    {
        // Legacy actual block timestamps have no zone; only the established UTC storage contract is supported.
        $valid = config('app.timezone') === 'UTC' && date_default_timezone_get() === 'UTC';
        $revision = (int) DB::table('engineering_availability_changes')->where('property_id', $propertyId)->max('revision');
        $catalogRevision = (int) DB::table('housekeeping_catalog_changes')->where('property_id', $propertyId)->max('revision');
        $rooms = DB::table('rooms')->where('property_id', $propertyId)->orderBy('id')->get(['id', 'room_number', 'room_type', 'is_active', 'deleted_at'])
            ->map(fn ($room) => (array) $room)->all();
        $roomIds = array_column($rooms, 'id');
        $eligible = array_values(array_map(fn ($room) => $room['id'], array_filter($rooms, fn ($room) => $room['is_active'] && $room['deleted_at'] === null)));
        $changes = DB::table('engineering_availability_changes')->where('property_id', $propertyId)->orderBy('revision')->get();
        $latest = [];
        $valid = $valid && $changes->count() === $revision;
        foreach ($changes as $change) {
            $latest[$change->block_id] = json_decode($change->after_state, true);
        }
        $blocks = [];
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
        foreach (DB::table('engineering_room_availability_blocks')->where('property_id', $propertyId)->orderBy('id')->get() as $block) {
            $start = $this->storedInstant($block->started_at);
            $end = $this->storedInstant($block->released_at);
            $valid = $valid && in_array($block->room_id, $roomIds, true) && $start !== null && $start <= $now
                && (($block->block_status === 'ACTIVE' && $block->released_at === null && $block->released_by === null && $block->release_reason === null)
                || ($block->block_status === 'RELEASED' && $end !== null && $end >= $start && $end <= $now && $block->release_reason !== null))
                && (($block->source_type === null) === ($block->source_id === null));
            if (array_key_exists($block->id, $latest)) {
                $expected = $latest[$block->id];
                $actual = array_intersect_key((array) $block, array_flip(['id', 'property_id', 'room_id', 'block_status', 'started_at', 'started_by', 'released_at', 'released_by', 'source_type', 'source_id']));
                if (is_array($expected)) {
                    ksort($expected);
                    ksort($actual);
                }
                $valid = $valid && $expected === $actual;
                unset($latest[$block->id]);
            }
            $blocks[] = [
                'id' => $block->id, 'room_id' => $block->room_id, 'status' => $block->block_status,
                'started_at' => $start, 'released_at' => $end,
                'source_type' => $block->source_type, 'source_id' => $block->source_id,
                'started_by' => $block->started_by, 'released_by' => $block->released_by,
            ];
        }
        $snapshot = ['property_id' => $propertyId, 'timezone' => $property->timezone, 'catalog_revision' => $catalogRevision,
            'rooms' => $rooms, 'eligible_rooms' => $eligible, 'blocks' => $blocks];
        $valid = $valid && $eligible !== [] && $latest === [];

        return ['revision' => $revision, 'valid' => $valid, 'snapshot' => $snapshot,
            'digest' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))];
    }
}
