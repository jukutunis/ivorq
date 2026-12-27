<?php

namespace Modules\Foundation\Property\Services;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodBoundary;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodWindow;

/**
 * D04-F2 internal pure arithmetic. Never loads Property defaults, authorizes an
 * actor, writes policy, certifies coverage or returns commercial availability.
 * Callers must supply an entire authoritative timeline in a future reviewed
 * integration; absence or inconsistency returns null (UNKNOWN).
 */
final class CapacityPeriodResolver
{
    private const RULE_PADDING = 172800;

    /**
     * A deterministic digest of offsets/transitions across an explicit boundary
     * coverage interval (including its exclusive-night end anchor).
     * Not an approval and not derived from the server's default timezone.
     */
    public function rules(string $zone, string $first, string $last): ?string
    {
        $from = $this->date($first);
        $to = $this->date($last);
        $tz = $this->zone($zone);
        if (! $from || ! $to || ! $tz || $to <= $from) {
            return null;
        }
        $transitions = $tz->getTransitions(
            $from->getTimestamp() - self::RULE_PADDING,
            $to->getTimestamp() + self::RULE_PADDING,
        );
        if ($transitions === false) {
            return null;
        }
        return $this->digest(['capacity-rules-v1', $zone, $first, $last,
            array_map(static fn (array $row): array => [(int) $row['ts'], (int) $row['offset']], $transitions)]);
    }

    /**
     * Timeline rows have property_id, id, revision, effective_date, zone,
     * anchor (HH:mm or HH:mm:ss), coverage_first, coverage_last (inclusive
     * boundary labels), coverage_id, coverage_revision, coverage_approval_ref,
     * rules_digest and approval_ref. The reference is opaque
     * provenance, NOT verification of approval. No default or implicit policy.
     * This foundation supports unique mappings only.
     */
    public function resolve(string $propertyId, string $night, array $timeline): ?CapacityPeriodWindow
    {
        $date = $this->date($night);
        if (! $date || $propertyId === '' || preg_match('//u', $propertyId) !== 1 || $timeline === [] || ! array_is_list($timeline)) {
            return null;
        }
        $next = $date->modify('+1 day')->format('Y-m-d');
        if (! $this->date($next)) {
            return null;
        }

        $previousDate = null;
        $previousCoverageLast = null;
        $previousRevision = 0;
        $ids = [];
        $coverageIds = [];
        foreach ($timeline as $row) {
            if (! is_array($row) || ! $this->validVersion($propertyId, $row)
                || ($previousDate !== null && $row['effective_date'] <= $previousDate)
                || ($previousCoverageLast !== null && $previousCoverageLast > $row['effective_date'])
                || $row['revision'] <= $previousRevision || isset($ids[$row['id']]) || isset($coverageIds[$row['coverage_id']])) {
                return null;
            }
            $previousDate = $row['effective_date'];
            $previousCoverageLast = $row['coverage_last'];
            $previousRevision = $row['revision'];
            $ids[$row['id']] = true;
            $coverageIds[$row['coverage_id']] = true;
        }

        $first = $this->applicable($night, $timeline);
        $last = $this->applicable($next, $timeline);
        if (! $first || ! $last || $first['coverage_last'] < $next) {
            return null;
        }
        $start = $this->boundary($propertyId, $night, $first);
        $end = $this->boundary($propertyId, $next, $last);
        if (! $start || ! $end) {
            return null;
        }
        $elapsed = (new DateTimeImmutable($end->utc))->getTimestamp()
            - (new DateTimeImmutable($start->utc))->getTimestamp();
        if ($elapsed <= 0) {
            return null;
        }
        // Future explicit transition-impact review is not implemented. A zone
        // or anchor change with unusual elapsed duration cannot be inferred safe.
        if ($first['id'] !== $last['id']
            && ($start->zone !== $end->zone || $start->localAnchor !== $end->localAnchor)
            && $elapsed !== 86400) {
            return null;
        }
        return new CapacityPeriodWindow($start, $end, $elapsed);
    }

    private function validVersion(string $propertyId, array $row): bool
    {
        foreach (['property_id', 'id', 'effective_date', 'zone', 'anchor',
            'coverage_first', 'coverage_last', 'coverage_id', 'coverage_approval_ref', 'rules_digest', 'approval_ref'] as $key) {
            if (! isset($row[$key]) || ! is_string($row[$key]) || trim($row[$key]) === '' || preg_match('//u', $row[$key]) !== 1) {
                return false;
            }
        }
        return $row['property_id'] === $propertyId
            && isset($row['revision']) && is_int($row['revision']) && $row['revision'] > 0
            && isset($row['coverage_revision']) && is_int($row['coverage_revision']) && $row['coverage_revision'] > 0
            && $this->date($row['effective_date']) !== null
            && $this->date($row['coverage_first']) !== null
            && $this->date($row['coverage_last']) !== null
            && $row['coverage_first'] >= $row['effective_date']
            && $row['coverage_last'] > $row['coverage_first']
            && $this->zone($row['zone']) !== null
            && $this->anchor($row['anchor']) !== null
            && preg_match('/\A[a-f0-9]{64}\z/', $row['rules_digest']) === 1;
    }

    private function applicable(string $date, array $timeline): ?array
    {
        $selected = null;
        foreach ($timeline as $row) {
            if ($row['effective_date'] > $date) {
                break;
            }
            $selected = $row;
        }
        // Never fall back to an older version if the selected version lacks coverage.
        if (! $selected || $date < $selected['coverage_first'] || $date > $selected['coverage_last']) {
            return null;
        }
        $current = $this->rules($selected['zone'], $selected['coverage_first'], $selected['coverage_last']);
        return $current !== null && hash_equals($selected['rules_digest'], $current) ? $selected : null;
    }

    private function boundary(string $propertyId, string $date, array $row): ?CapacityPeriodBoundary
    {
        $tz = $this->zone($row['zone']);
        $anchor = $this->anchor($row['anchor']);
        $wall = $date.' '.$anchor;
        $nominal = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, new DateTimeZone('UTC'));
        if (! $tz || ! $nominal || $nominal->format('Y-m-d H:i:s') !== $wall) {
            return null;
        }
        $seconds = $nominal->getTimestamp();
        $transitions = $tz->getTransitions($seconds - self::RULE_PADDING, $seconds + self::RULE_PADDING);
        if ($transitions === false) {
            return null;
        }
        $candidates = [];
        foreach (array_unique(array_column($transitions, 'offset')) as $offset) {
            $utc = new DateTimeImmutable('@'.($seconds - $offset));
            $local = $utc->setTimezone($tz);
            if ($local->format('Y-m-d H:i:s') === $wall && $local->getOffset() === $offset) {
                $candidates[$utc->getTimestamp()] = [$utc, $offset];
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }
        [$utc, $offset] = reset($candidates);
        $versionDigest = $this->digest(['capacity-version-v1', $propertyId, $row['id'], $row['revision'],
            $row['effective_date'], $row['zone'], $anchor, $row['approval_ref']]);
        $coverageDigest = $this->digest(['capacity-coverage-v1', $versionDigest, $row['coverage_id'],
            $row['coverage_revision'], $row['coverage_first'], $row['coverage_last'],
            $row['rules_digest'], $row['coverage_approval_ref']]);
        if (! $this->date($utc->format('Y-m-d'))) {
            return null;
        }
        return new CapacityPeriodBoundary($propertyId, $date, $row['id'], $versionDigest,
            $row['coverage_id'], $coverageDigest, $row['zone'], $anchor, $offset,
            $utc->format('Y-m-d\TH:i:s\Z'), $row['rules_digest']);
    }

    private function date(string $date): ?DateTimeImmutable
    {
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1 || str_starts_with($date, '0000')) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    private function zone(string $zone): ?DateTimeZone
    {
        static $zones = null;
        $zones ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL), true);
        return isset($zones[$zone]) ? new DateTimeZone($zone) : null;
    }

    private function anchor(string $anchor): ?string
    {
        return preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $anchor) === 1
            ? (strlen($anchor) === 5 ? $anchor.':00' : $anchor) : null;
    }

    private function digest(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
