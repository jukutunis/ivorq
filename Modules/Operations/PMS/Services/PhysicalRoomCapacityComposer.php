<?php

namespace Modules\Operations\PMS\Services;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodReadEvidence;
use Modules\Operations\PMS\ValueObjects\PhysicalRoomCapacityEvidence;

/**
 * F10 pure, dormant arithmetic over synthetic normalized evidence packets.
 * No DB, authorization, raw source interpretation or commercial availability.
 * Future real callers must supply independently approved owner refs and an
 * exact coherent snapshot under the common transaction gate.
 */
final class PhysicalRoomCapacityComposer
{
    private const OWNERS = ['HK', 'ENGINEERING', 'PMS'];

    private const PACKET_KEYS = ['owner', 'company_id', 'property_id', 'night', 'exclusive_date',
        'window_digest', 'start_boundary_digest', 'end_boundary_digest', 'certificate_id',
        'revision', 'source_digest', 'complete', 'coverage_from', 'coverage_until',
        'catalogue_digest', 'payload', 'payload_digest'];

    public function compose(
        CapacityPeriodReadEvidence $window,
        string $companyId,
        string $roomTypeId,
        array $expected,
        array $packets,
    ): ?PhysicalRoomCapacityEvidence {
        if (! $this->validWindow($window) || ! $this->id($companyId) || ! $this->id($roomTypeId)
            || array_keys($expected) !== self::OWNERS || array_keys($packets) !== self::OWNERS) {
            return null;
        }

        $catalogue = $packets['HK'];
        if (! $this->validPacket($catalogue, $expected['HK'], 'HK', $companyId, $window, null)) {
            return null;
        }
        $rooms = $this->catalogue($catalogue['payload'], $roomTypeId);
        if ($rooms === null || ! $this->matchesDigest($catalogue)) {
            return null;
        }

        $eligible = [];
        foreach ($rooms as $room) {
            if ($room['room_type_id'] === $roomTypeId) {
                $eligible[] = $room['room_id'];
            }
        }
        $eligibleSet = $this->set($eligible);
        $universe = $this->set(array_column($rooms, 'room_id'));
        $blocked = [];
        foreach (['ENGINEERING', 'PMS'] as $owner) {
            $packet = $packets[$owner];
            if (! $this->validPacket($packet, $expected[$owner], $owner, $companyId, $window, $catalogue['payload_digest'])) {
                return null;
            }
            $overlap = $this->overlap($packet['payload'], $universe, $window);
            if ($overlap === null || ! $this->matchesDigest($packet)) {
                return null;
            }
            foreach ($overlap as $roomId) {
                if (isset($eligibleSet['id:'.$roomId])) {
                    $blocked['id:'.$roomId] = $roomId;
                }
            }
        }

        $blockedRoomIds = array_values($blocked);
        sort($blockedRoomIds, SORT_STRING);

        return new PhysicalRoomCapacityEvidence($companyId, $window->propertyId, $window->night,
            $window->exclusiveEndDate, $window->windowDigest, $roomTypeId, $catalogue['payload_digest'],
            $packets['ENGINEERING']['payload_digest'], $packets['PMS']['payload_digest'], $eligible, $blockedRoomIds);
    }

    private function validWindow(CapacityPeriodReadEvidence $window): bool
    {
        $date = $this->date($window->night);
        $start = $this->instant($window->startUtc);
        $end = $this->instant($window->endUtc);
        return $this->id($window->propertyId) && $date !== null
            && $this->date($window->exclusiveEndDate) !== null
            && $date->modify('+1 day')->format('Y-m-d') === $window->exclusiveEndDate
            && $start !== null && $end !== null && $end > $start
            && $end->getTimestamp() - $start->getTimestamp() === $window->elapsedSeconds
            && $this->digest($window->startBoundaryDigest) && $this->digest($window->endBoundaryDigest)
            && $window->startBoundaryDigest !== $window->endBoundaryDigest
            && $this->digest($window->windowDigest)
            && $this->hash(['capacity-window-v1', $window->startBoundaryDigest,
                $window->endBoundaryDigest, $window->elapsedSeconds]) === $window->windowDigest;
    }

    private function validPacket(mixed $packet, mixed $ref, string $owner, string $company,
        CapacityPeriodReadEvidence $window, ?string $catalogueDigest): bool
    {
        if (! is_array($packet) || array_keys($packet) !== self::PACKET_KEYS
            || ! is_array($ref) || array_keys($ref) !== ['certificate_id', 'revision', 'source_digest', 'payload_digest']
            || $packet['owner'] !== $owner || $packet['company_id'] !== $company
            || $packet['property_id'] !== $window->propertyId || $packet['night'] !== $window->night
            || $packet['exclusive_date'] !== $window->exclusiveEndDate
            || $packet['window_digest'] !== $window->windowDigest
            || $packet['start_boundary_digest'] !== $window->startBoundaryDigest
            || $packet['end_boundary_digest'] !== $window->endBoundaryDigest
            || ! $this->id($packet['certificate_id']) || ! is_int($packet['revision']) || $packet['revision'] < 0
            || ! $this->digest($packet['source_digest']) || ! $this->digest($packet['payload_digest'])
            || $packet['complete'] !== true || $packet['catalogue_digest'] !== $catalogueDigest
            || $ref['certificate_id'] !== $packet['certificate_id'] || $ref['revision'] !== $packet['revision']
            || $ref['source_digest'] !== $packet['source_digest'] || $ref['payload_digest'] !== $packet['payload_digest']) {
            return false;
        }
        if ($owner === 'HK') {
            return $this->date($packet['coverage_from']) !== null && $this->date($packet['coverage_until']) !== null
                && $packet['coverage_from'] <= $window->night && $packet['coverage_until'] >= $window->exclusiveEndDate;
        }

        return $this->instant($packet['coverage_from']) !== null && $this->instant($packet['coverage_until']) !== null
            && $packet['coverage_from'] <= $window->startUtc && $packet['coverage_until'] >= $window->endUtc;
    }

    /** Entire active room universe; all rows must be valid even for other types. */
    private function catalogue(mixed $payload, string $roomTypeId): ?array
    {
        if (! is_array($payload) || array_keys($payload) !== ['types', 'rooms']
            || ! is_array($payload['types']) || ! array_is_list($payload['types']) || $payload['types'] === []
            || ! is_array($payload['rooms']) || ! array_is_list($payload['rooms']) || $payload['rooms'] === []) {
            return null;
        }

        $types = [];
        $previous = null;
        foreach ($payload['types'] as $type) {
            if (! $this->id($type) || ($previous !== null && strcmp($previous, $type) >= 0)) {
                return null;
            }
            $types['id:'.$type] = true;
            $previous = $type;
        }
        if (! isset($types['id:'.$roomTypeId])) {
            return null;
        }

        $previous = null;
        foreach ($payload['rooms'] as $room) {
            if (! is_array($room) || array_keys($room) !== ['room_id', 'room_type_id']
                || ! $this->id($room['room_id']) || ! $this->id($room['room_type_id'])
                || ! isset($types['id:'.$room['room_type_id']])
                || ($previous !== null && strcmp($previous, $room['room_id']) >= 0)) {
                return null;
            }
            $previous = $room['room_id'];
        }

        return $payload['rooms'];
    }

    /** Validate all source rows, then return each positively overlapping room. */
    private function overlap(mixed $payload, array $universe, CapacityPeriodReadEvidence $window): ?array
    {
        if (! is_array($payload) || ! array_is_list($payload)) {
            return null;
        }
        $overlap = [];
        $previous = null;
        foreach ($payload as $block) {
            if (! is_array($block) || array_keys($block) !== ['block_id', 'room_id', 'start_utc', 'end_utc']
                || ! $this->id($block['block_id']) || ! $this->id($block['room_id'])
                || ! isset($universe['id:'.$block['room_id']])
                || ($previous !== null && strcmp($previous, $block['block_id']) >= 0)
                || $this->instant($block['start_utc']) === null
                || ($block['end_utc'] !== null && ($this->instant($block['end_utc']) === null
                    || $block['end_utc'] < $block['start_utc']))) {
                return null;
            }
            $previous = $block['block_id'];
            if ($block['start_utc'] < $window->endUtc && ($block['end_utc'] === null
                    || ($block['end_utc'] > $block['start_utc'] && $block['end_utc'] > $window->startUtc))) {
                $overlap[] = $block['room_id'];
            }
        }

        return $overlap;
    }

    private function matchesDigest(array $packet): bool
    {
        return $this->hash(['physical-capacity-packet-v1', $packet['owner'], $packet['company_id'],
            $packet['property_id'], $packet['night'], $packet['exclusive_date'], $packet['window_digest'],
            $packet['start_boundary_digest'], $packet['end_boundary_digest'], $packet['certificate_id'],
            $packet['revision'], $packet['source_digest'], $packet['complete'], $packet['coverage_from'],
            $packet['coverage_until'], $packet['catalogue_digest'], $packet['payload']]) === $packet['payload_digest'];
    }

    private function set(array $ids): array
    {
        $set = [];
        foreach ($ids as $id) {
            $set['id:'.$id] = true;
        }

        return $set;
    }

    private function id(mixed $value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value
            && preg_match('//u', $value) === 1 && preg_match('/[\x00-\x1f\x7f]/', $value) === 0;
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private function hash(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) === 1
            ? $this->parse($value, 'Y-m-d') : null;
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value) === 1
            ? $this->parse($value, 'Y-m-d\TH:i:s\Z') : null;
    }

    private function parse(string $value, string $format): ?DateTimeImmutable
    {
        if (str_starts_with($value, '0000')) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));

        return $parsed && $parsed->format($format) === $value ? $parsed : null;
    }
}
