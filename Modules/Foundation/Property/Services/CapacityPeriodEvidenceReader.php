<?php

namespace Modules\Foundation\Property\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Modules\Foundation\Property\Contracts\CapacityPeriodReadAuthority;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodBoundary;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodReadEvidence;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodReadSelection;

/**
 * Dormant single-night retained-evidence reader. Requires an independently
 * authorized selection; never supplies approval, actual availability, or a
 * production binding. No existing callers; PostgreSQL only.
 */
final class CapacityPeriodEvidenceReader
{
    public function __construct(
        private readonly CapacityPeriodReadAuthority $authority,
        private readonly CapacityPeriodResolver $resolver,
    ) {}

    public function read(string $propertyId, string $night): ?CapacityPeriodReadEvidence
    {
        $date = $this->date($night);
        if (! $date || ! $this->date($date->modify('+1 day')->format('Y-m-d'))) {
            return null;
        }

        $selection = $this->authority->select($propertyId, $night);
        $this->assertScope($selection, $propertyId, $night);
        if ($selection->windowDigest === null || DB::getDriverName() !== 'pgsql') {
            return null;
        }

        return DB::transaction(function () use ($selection, $propertyId, $night): ?CapacityPeriodReadEvidence {
            $property = DB::table('properties')->where('id', $propertyId)->where('company_id', $selection->companyId)
                ->where('is_active', true)->whereNull('deleted_at')->lock('for no key update')->first(['id']);
            if (! $property || ! DB::table('companies')->where('id', $selection->companyId)
                    ->where('is_active', true)->whereNull('deleted_at')->exists()) {
                $this->deny();
            }

            $locked = $this->authority->select($propertyId, $night);
            $this->assertScope($locked, $propertyId, $night);
            if (! $selection->sameAs($locked)) {
                $this->deny();
            }

            return $this->verify($locked);
        });
    }

    private function verify(CapacityPeriodReadSelection $selection): ?CapacityPeriodReadEvidence
    {
        $propertyId = $selection->propertyId;
        $versions = DB::table('property_capacity_policy_versions')->where('property_id', $propertyId)
            ->orderBy('effective_date')->get(['id', 'revision', 'effective_date', 'zone_name',
                'local_anchor', 'approval_ref', 'version_digest']);
        $coverages = DB::table('property_capacity_coverage_revisions')->where('property_id', $propertyId)
            ->get(['id', 'policy_id', 'version_digest', 'effective_date', 'local_anchor', 'revision',
                'first_boundary_date', 'last_boundary_date', 'rule_digest', 'approval_ref', 'coverage_digest']);
        // Conservative initial reader: one exact selected coverage per policy.
        // Additional revisions or policies require explicit cutover support.
        if ($versions->isEmpty() || $versions->count() !== count($selection->timeline)
            || $coverages->count() !== $versions->count()) {
            return null;
        }

        $timeline = [];
        $coverageById = [];
        foreach ($versions as $index => $version) {
            $ref = $selection->timeline[$index];
            $matches = $coverages->filter(fn (object $row): bool => $row->policy_id === $version->id);
            if ($matches->count() !== 1) {
                return null;
            }
            $coverage = $matches->first();
            if ($ref['version_id'] !== $version->id || $ref['coverage_id'] !== $coverage->id
                || $ref['version_digest'] !== $version->version_digest || $ref['coverage_digest'] !== $coverage->coverage_digest
                || $coverage->version_digest !== $version->version_digest
                || $coverage->effective_date !== $version->effective_date || $coverage->local_anchor !== $version->local_anchor) {
                return null;
            }
            $versionDigest = $this->digest(['capacity-version-v1', $propertyId, $version->id,
                (int) $version->revision, $version->effective_date, $version->zone_name,
                $version->local_anchor, $version->approval_ref]);
            $coverageDigest = $this->digest(['capacity-coverage-v1', $versionDigest, $coverage->id,
                (int) $coverage->revision, $coverage->first_boundary_date, $coverage->last_boundary_date,
                $coverage->rule_digest, $coverage->approval_ref]);
            $ruleDigest = $this->resolver->rules($version->zone_name, $coverage->first_boundary_date, $coverage->last_boundary_date);
            if ($versionDigest !== $version->version_digest || $coverageDigest !== $coverage->coverage_digest
                || $ruleDigest === null || $ruleDigest !== $coverage->rule_digest) {
                return null;
            }

            $timeline[] = ['property_id' => $propertyId, 'id' => $version->id, 'revision' => (int) $version->revision,
                'effective_date' => $version->effective_date, 'zone' => $version->zone_name, 'anchor' => $version->local_anchor,
                'coverage_first' => $coverage->first_boundary_date, 'coverage_last' => $coverage->last_boundary_date,
                'coverage_id' => $coverage->id, 'coverage_revision' => (int) $coverage->revision,
                'rules_digest' => $coverage->rule_digest, 'approval_ref' => $version->approval_ref,
                'coverage_approval_ref' => $coverage->approval_ref];
            $coverageById[$coverage->id] = $coverage;
        }

        $window = $this->resolver->resolve($propertyId, $selection->night, $timeline);
        if ($window === null || $window->digest !== $selection->windowDigest) {
            return null;
        }

        $rows = DB::table('property_capacity_boundaries')->where('property_id', $propertyId)
            ->whereIn('date_label', [$window->start->date, $window->end->date])
            ->get(['date_label', 'policy_id', 'version_digest', 'coverage_id', 'coverage_digest',
                'first_boundary_date', 'last_boundary_date', 'rule_digest', 'local_anchor', 'offset_seconds',
                'utc_instant', 'evidence_digest'])->keyBy('date_label');
        if ($rows->count() !== 2
            || ! $this->matchesBoundary($window->start, $rows->get($window->start->date), $coverageById[$window->start->coverageId])
            || ! $this->matchesBoundary($window->end, $rows->get($window->end->date), $coverageById[$window->end->coverageId])) {
            return null;
        }
        $row = DB::table('property_capacity_windows')->where('property_id', $propertyId)->where('night_date', $window->start->date)
            ->first(['end_date', 'start_coverage_last', 'start_boundary_digest', 'end_boundary_digest', 'start_utc', 'end_utc', 'evidence_digest']);
        if (! $row || $row->end_date !== $window->end->date
            || $row->start_coverage_last !== $coverageById[$window->start->coverageId]->last_boundary_date
            || $row->start_boundary_digest !== $window->start->digest || $row->end_boundary_digest !== $window->end->digest
            || $this->utc($row->start_utc) !== $window->start->utc || $this->utc($row->end_utc) !== $window->end->utc
            || $row->evidence_digest !== $window->digest) {
            return null;
        }

        return new CapacityPeriodReadEvidence($propertyId, $window->start->date, $window->end->date,
            $window->start->utc, $window->end->utc, $window->elapsedSeconds,
            $window->start->digest, $window->end->digest, $window->digest);
    }

    private function matchesBoundary(CapacityPeriodBoundary $expected, ?object $row, object $coverage): bool
    {
        return $row !== null && $row->date_label === $expected->date
            && $row->policy_id === $expected->versionId && $row->version_digest === $expected->versionDigest
            && $row->coverage_id === $expected->coverageId && $row->coverage_digest === $expected->coverageDigest
            && $row->first_boundary_date === $coverage->first_boundary_date && $row->last_boundary_date === $coverage->last_boundary_date
            && $row->rule_digest === $expected->ruleDigest && $row->local_anchor === $expected->localAnchor
            && (int) $row->offset_seconds === $expected->offsetSeconds
            && $this->utc($row->utc_instant) === $expected->utc && $row->evidence_digest === $expected->digest;
    }

    private function date(string $value): ?DateTimeImmutable
    {
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1 || str_starts_with($value, '0000')) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function utc(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function digest(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function assertScope(CapacityPeriodReadSelection $selection, string $propertyId, string $night): void
    {
        if ($selection->propertyId !== $propertyId || $selection->night !== $night) {
            $this->deny();
        }
    }

    private function deny(): never
    {
        throw new AuthorizationException('Capacity-period evidence access is not authorized.');
    }
}
