<?php

namespace Modules\Operations\PMS\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Operations\Housekeeping\Models\Room;
use Modules\Operations\PMS\Enums\RoomBlockStatusEnum;
use Modules\Operations\PMS\Events\RoomBlockCreated;
use Modules\Operations\PMS\Events\RoomBlockReleased;
use Modules\Operations\PMS\Models\RoomBlock;
use Modules\Operations\PMS\Repositories\RoomBlockRepository;

class RoomBlockService
{
    public function __construct(
        private RoomBlockRepository $roomBlockRepository,
        private PmsPropertyAuthority $authority,
        private PmsServiceInput $input,
    ) {}

    public function paginate(?array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $this->authority->require('pms.room-block.view');

        return $this->roomBlockRepository->paginate($filters, $perPage);
    }

    public function find(string $id): RoomBlock
    {
        $this->authority->require('pms.room-block.view');

        return $this->roomBlockRepository->find($id);
    }

    public function create(array $data): RoomBlock
    {
        [$actor, $propertyId] = $this->authority->require('pms.room-block.create');
        abort_if(array_intersect(array_keys($data), ['property_id', 'status', 'released_at', 'released_by']) !== [], 422);
        $block = DB::transaction(function () use ($data, $propertyId, $actor): RoomBlock {
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.create');
            abort_unless(is_string($data['room_id'] ?? null), 422);
            $this->assertRoom($propertyId, $data['room_id']);
            $data = $this->input->roomBlock($data, true);
            $this->assertNoOverlap($data['room_id'], $data['start_at'], $data['end_at'] ?? null);

            $block = RoomBlock::create($data + [
                'property_id' => $propertyId, 'status' => RoomBlockStatusEnum::Active->value,
            ])->fresh();
            $this->recordObservation($propertyId, $actor->id, 'create', null, $block);

            return $block;
        });

        event(new RoomBlockCreated($block));

        return $block;
    }

    public function update(string $id, array $data): RoomBlock
    {
        [$actor, $propertyId] = $this->authority->require('pms.room-block.edit');
        abort_if(array_intersect(array_keys($data), ['property_id', 'status', 'released_at', 'released_by']) !== [], 422);
        return DB::transaction(function () use ($id, $data, $propertyId, $actor): RoomBlock {
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.edit');
            $existing = $this->locked($id, $propertyId);
            if (array_key_exists('room_id', $data)) {
                abort_unless(is_string($data['room_id']), 422);
                $this->assertRoom($propertyId, $data['room_id']);
            }
            $data = $this->input->roomBlock($data, false,
                $existing->start_at?->toDateTimeString(), $existing->end_at?->toDateTimeString());
            $merged = [
                'room_id' => $data['room_id'] ?? $existing->room_id,
                'block_type' => $data['block_type'] ?? $existing->block_type->value,
                'reason' => array_key_exists('reason', $data) ? $data['reason'] : $existing->reason?->value,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing->notes,
                'start_at' => $data['start_at'] ?? $existing->start_at?->toDateTimeString(),
                'end_at' => array_key_exists('end_at', $data) ? $data['end_at'] : $existing->end_at?->toDateTimeString(),
            ];
            $this->input->roomBlock($merged, true);
            $this->assertRoom($propertyId, $merged['room_id']);
            if ($existing->status === RoomBlockStatusEnum::Active) {
                $this->assertNoOverlap($merged['room_id'], $merged['start_at'], $merged['end_at'], $id);
            }
            $before = $this->observedState($existing);
            $existing->update($data);
            $after = $existing->fresh();
            $this->recordObservation($propertyId, $actor->id, 'update', $before, $after);

            return $after;
        });
    }

    /** The retained block is not a disposable row; deletion is always denied. */
    public function delete(string $id): never
    {
        $this->authority->require('pms.room-block.view');
        [$actor, $propertyId] = $this->authority->require('pms.room-block.delete');

        DB::transaction(function () use ($id, $propertyId, $actor): never {
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.delete');
            // Revalidate current authority after waiting for the Property gate.
            $this->authority->require('pms.room-block.view');
            [, $currentPropertyId] = $this->authority->require('pms.room-block.delete');
            abort_unless($currentPropertyId === $propertyId, 403);
            $this->locked($id, $propertyId);

            abort(409, RoomBlock::DELETION_DISABLED);
        });
    }

    public function release(string $id): RoomBlock
    {
        [$actor, $propertyId] = $this->authority->require('pms.room-block.edit');
        $block = DB::transaction(function () use ($id, $propertyId, $actor): RoomBlock {
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.edit');
            $block = $this->locked($id, $propertyId);
            $this->assertTransition($block, RoomBlockStatusEnum::Released);
            $before = $this->observedState($block);
            $block->update([
                'status' => RoomBlockStatusEnum::Released,
                'released_at' => now(),
                'released_by' => $actor->id,
            ]);
            $after = $block->fresh();
            $this->recordObservation($propertyId, $actor->id, 'release', $before, $after);

            return $after;
        });

        event(new RoomBlockReleased($block));

        return $block;
    }

    public function expire(string $id): RoomBlock
    {
        [$actor, $propertyId] = $this->authority->require('pms.room-block.edit');

        return DB::transaction(function () use ($id, $propertyId, $actor): RoomBlock {
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.edit');
            $block = $this->locked($id, $propertyId);
            $this->assertTransition($block, RoomBlockStatusEnum::Expired);
            $before = $this->observedState($block);
            $block->update(['status' => RoomBlockStatusEnum::Expired]);
            $after = $block->fresh();
            $this->recordObservation($propertyId, $actor->id, 'expire', $before, $after);

            return $after;
        });
    }

    public function hasOverlap(
        string $roomId,
        string $startAt,
        ?string $endAt,
        ?string $excludeId = null
    ): bool {
        $this->authority->require('pms.room-block.view');

        return $this->roomBlockRepository->hasOverlap($roomId, $startAt, $endAt, $excludeId);
    }

    public function expireOverdue(): int
    {
        [$actor, $propertyId] = $this->authority->require('pms.room-block.edit');

        return DB::transaction(function () use ($propertyId, $actor): int {
            $this->authority->lockForMutation($actor, $propertyId, 'pms.room-block.edit');

            $cutoff = now();
            $eligible = RoomBlock::query()->where('property_id', $propertyId)->where('status', RoomBlockStatusEnum::Active)
                ->whereNotNull('end_at')->where('end_at', '<=', $cutoff);
            $blocks = (clone $eligible)->orderBy('id')->lockForUpdate()->get();
            if ($blocks->isEmpty()) {
                return 0;
            }

            // Keep the bulk update (no per-model events or different audit-column behavior).
            $ids = $blocks->modelKeys();
            $count = $eligible->whereKey($ids)->update(['status' => RoomBlockStatusEnum::Expired]);
            if ($count !== count($ids)) {
                throw new \RuntimeException('Room-block expiry observation count mismatch.');
            }
            $afterRows = RoomBlock::query()->where('property_id', $propertyId)->whereKey($ids)->get()->keyBy('id');
            if ($afterRows->count() !== $count) {
                throw new \RuntimeException('Room-block expiry observation rows missing.');
            }
            foreach ($blocks as $block) {
                $after = $afterRows->get($block->id);
                if (! $after instanceof RoomBlock || $after->status !== RoomBlockStatusEnum::Expired) {
                    throw new \RuntimeException('Room-block expiry observation state mismatch.');
                }
                $this->recordObservation($propertyId, $actor->id, 'expire_overdue', $this->observedState($block), $after);
            }

            return $count;
        });
    }

    /** Exact persisted lifecycle fields only; these are not effective availability intervals. */
    private function observedState(RoomBlock $block): array
    {
        $state = [];
        foreach (['room_id', 'block_type', 'status', 'reason', 'start_at', 'end_at', 'released_at', 'released_by'] as $field) {
            $state[$field] = $block->getRawOriginal($field);
        }

        return $state;
    }

    /** Private helper: called only after the existing authorized Property gate in the same transaction. */
    private function recordObservation(string $propertyId, string $actorId, string $operation, ?array $before, RoomBlock $block): void
    {
        if (DB::transactionLevel() < 1 || $block->property_id !== $propertyId) {
            throw new \LogicException('Room-block observation requires the scoped mutation transaction.');
        }
        $after = $this->observedState($block);
        if ($before === $after) {
            if ($operation !== 'update') {
                throw new \RuntimeException('Room-block transition did not change observed state.');
            }

            return;
        }
        $revision = (int) DB::table('pms_room_block_changes')->where('property_id', $propertyId)->max('revision') + 1;
        DB::table('pms_room_block_changes')->insert([
            'property_id' => $propertyId,
            'revision' => $revision,
            'block_id' => $block->id,
            'operation' => $operation,
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'actor_id' => $actorId,
            'recorded_at' => now()->utc()->format('Y-m-d H:i:sP'),
        ]);
    }

    private function locked(string $id, string $propertyId): RoomBlock
    {
        return RoomBlock::query()->where('property_id', $propertyId)->lockForUpdate()->findOrFail($id);
    }

    private function assertRoom(string $propertyId, string $roomId): void
    {
        abort_unless(Room::query()->where('property_id', $propertyId)->whereKey($roomId)->exists(), 422);
    }

    private function assertNoOverlap(string $roomId, string $startAt, ?string $endAt, ?string $excludeId = null): void
    {
        if ($this->roomBlockRepository->hasOverlap($roomId, $startAt, $endAt, $excludeId)) {
            throw ValidationException::withMessages([
                'room_id' => ['An active block already exists for this room during the requested period.'],
            ]);
        }
    }

    private function assertTransition(RoomBlock $block, RoomBlockStatusEnum $target): void
    {
        if (! $block->status->canTransitionTo($target)) {
            throw ValidationException::withMessages([
                'status' => ["Cannot transition a room block in {$block->status->label()} status."],
            ]);
        }
    }
}
