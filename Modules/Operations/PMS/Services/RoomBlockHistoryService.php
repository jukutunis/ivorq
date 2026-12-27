<?php

namespace Modules\Operations\PMS\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Modules\Operations\PMS\Enums\RoomBlockReasonEnum;
use Modules\Operations\PMS\Enums\RoomBlockStatusEnum;
use Modules\Operations\PMS\Enums\RoomBlockTypeEnum;
use Modules\Operations\PMS\Models\RoomBlock;

/** Read-only observed history; never a physical-availability or historical-completeness certificate. */
class RoomBlockHistoryService
{
    private const FIELDS = ['room_id', 'block_type', 'status', 'reason', 'start_at', 'end_at', 'released_at', 'released_by'];

    private const DISPLAY_LIMIT = 500;

    public function __construct(private PmsPropertyAuthority $authority) {}

    /** The detail model and minimized history come from the same authorized snapshot. */
    public function read(string $id): array
    {
        [$actor, $propertyId] = $this->authority->require('pms.room-block.view');

        return DB::transaction(function () use ($actor, $propertyId, $id): array {
            // Reuse the same gate and current session/token recheck as cooperating PMS writers.
            // This read does not change a domain row, revision or permission.
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.view');
            $block = RoomBlock::query()->where('property_id', $propertyId)->lockForUpdate()->findOrFail($id);
            // The legacy block has independent Property and room FKs. The HK Room
            // model is not a Property-scoped model; validate before loading any detail.
            $roomLock = DB::getDriverName() === 'pgsql' ? 'for share' : true;
            abort_unless(DB::table('rooms')->where('property_id', $propertyId)->where('id', $block->room_id)
                ->lock($roomLock)->first(), 404);
            $block->load(['room' => fn ($query) => $query->where('property_id', $propertyId), 'releasedBy']);
            $history = $this->assess($propertyId, $block);

            return ['block' => $block, 'history' => $history];
        });
    }

    private function assess(string $propertyId, RoomBlock $block): array
    {
        $scope = DB::table('pms_room_block_changes')->where('property_id', $propertyId);
        $rows = (clone $scope)->where('block_id', $block->id)->orderBy('revision')
            ->limit(self::DISPLAY_LIMIT + 1)->get();
        if ($rows->count() > self::DISPLAY_LIMIT) {
            return $this->result('display_limit', [], ['display_limit_exceeded']);
        }
        if ($rows->isEmpty()) {
            return $this->result('unobserved', [], ['no_observations']);
        }

        $currentRaw = [];
        foreach (self::FIELDS as $field) {
            $currentRaw[$field] = $block->getRawOriginal($field);
        }
        $current = $this->state($currentRaw);
        if ($current === null) {
            return $this->result('inconsistent', [], ['invalid_current_state']);
        }

        $entries = [];
        $roomIds = [$current['room_id']];
        $issues = [];
        $previous = null;
        foreach ($rows as $row) {
            try {
                $before = $row->before_state === null ? null : $this->state(json_decode($row->before_state, true, 16, JSON_THROW_ON_ERROR));
                $after = $this->state(json_decode($row->after_state, true, 16, JSON_THROW_ON_ERROR));
                $recorded = (new DateTimeImmutable($row->recorded_at))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:sP');
            } catch (\Exception) {
                return $this->result('inconsistent', [], ['invalid_observation']);
            }
            $revision = (string) $row->revision;
            if (! preg_match('/^[1-9][0-9]*$/D', $revision) || ! $this->id($row->actor_id)
                || $after === null || ($row->before_state !== null && $before === null)
                || ! $this->validOperation($row->operation, $before, $after, $row->actor_id)) {
                return $this->result('inconsistent', [], ['invalid_observation']);
            }
            if ($entries !== [] && $previous !== $before) {
                $issues[] = 'broken_chain';
            }
            if ($before !== null) {
                $roomIds[] = $before['room_id'];
            }
            $roomIds[] = $after['room_id'];
            $entries[] = [
                'revision' => $revision, 'operation' => $row->operation,
                'actor_id' => $row->actor_id, 'recorded_at' => $recorded,
                'before' => $before, 'after' => $after,
            ];
            $previous = $after;
        }

        // Retired room IDs remain valid if the retained room belongs to this Property.
        // Do not resolve or expose arbitrary foreign room references in malformed history.
        $roomIds = array_values(array_unique($roomIds));
        $scopedIds = DB::table('rooms')->where('property_id', $propertyId)->whereIn('id', $roomIds)->pluck('id')->all();
        if (array_diff($roomIds, $scopedIds) !== []) {
            return $this->result('inconsistent', [], ['unscoped_room']);
        }

        $summary = (clone $scope)->selectRaw('count(*) as total, min(revision) as first_revision, max(revision) as last_revision')->first();
        if ((string) $summary->first_revision !== '1' || (string) $summary->total !== (string) $summary->last_revision) {
            $issues[] = 'property_revision_gap';
        }
        if ($previous !== $current) {
            $issues[] = 'current_state_mismatch';
        }
        if ($issues !== []) {
            return $this->result('inconsistent', $entries, array_values(array_unique($issues)));
        }
        if ($entries[0]['operation'] !== 'create') {
            return $this->result('legacy_origin', $entries, ['creation_not_observed']);
        }

        return $this->result('observed_consistent', $entries, []);
    }

    private function result(string $status, array $entries, array $issues): array
    {
        return [
            'status' => $status, 'entries' => $entries, 'issues' => $issues,
            'historical_completeness_verified' => false,
        ];
    }

    private function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/iD', $value) === 1;
    }

    private function storedTime(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            return false;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));

        return $time !== false && $time->format('Y-m-d H:i:s') === $value;
    }

    private function state(mixed $data): ?array
    {
        if (! is_array($data) || count($data) !== count(self::FIELDS) || array_diff(self::FIELDS, array_keys($data)) !== []
            || ! $this->id($data['room_id']) || ! is_string($data['block_type']) || ! RoomBlockTypeEnum::tryFrom($data['block_type'])
            || ! is_string($data['status']) || ! RoomBlockStatusEnum::tryFrom($data['status'])
            || ($data['reason'] !== null && (! is_string($data['reason']) || ! RoomBlockReasonEnum::tryFrom($data['reason'])))
            || ! $this->storedTime($data['start_at'])
            || ($data['end_at'] !== null && (! $this->storedTime($data['end_at']) || $data['end_at'] <= $data['start_at']))
            || ($data['released_at'] !== null && ! $this->storedTime($data['released_at']))
            || ($data['released_by'] !== null && ! $this->id($data['released_by']))) {
            return null;
        }
        // Canonical field order, neither extra fields nor unvalidated values reach the UI.
        $state = [];
        foreach (self::FIELDS as $field) {
            $state[$field] = $data[$field];
        }

        return $state;
    }

    private function validOperation(string $operation, ?array $before, array $after, string $actor): bool
    {
        if ($operation === 'create') {
            return $before === null && $after['status'] === 'active' && $after['released_at'] === null && $after['released_by'] === null;
        }
        if ($before === null || $before === $after) {
            return false;
        }

        return match ($operation) {
            'update' => $before['status'] === $after['status'] && $before['released_at'] === $after['released_at']
                && $before['released_by'] === $after['released_by'],
            'release' => in_array($before['status'], ['active', 'partially_used'], true)
                && $after['released_at'] !== null && $after['released_by'] === $actor
                && $after === array_replace($before, ['status' => 'released', 'released_at' => $after['released_at'], 'released_by' => $actor]),
            'expire' => in_array($before['status'], ['active', 'partially_used'], true)
                && $after === array_replace($before, ['status' => 'expired']),
            'expire_overdue' => $before['status'] === 'active' && $before['end_at'] !== null
                && $after === array_replace($before, ['status' => 'expired']),
            default => false,
        };
    }
}
