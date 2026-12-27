<?php

namespace Tests\Postgres\Foundation;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Foundation\Property\Contracts\CapacityPeriodReadAuthority;
use Modules\Foundation\Property\Services\CapacityPeriodEvidenceReader;
use Modules\Foundation\Property\Services\CapacityPeriodResolver;
use Modules\Foundation\Property\ValueObjects\CapacityPeriodReadSelection;
use Tests\PostgresTestCase;

/** Synthetic-only retained evidence. No real authorization or operational consumer. */
class CapacityPeriodEvidenceReaderTest extends PostgresTestCase
{
    use RefreshDatabase;

    private const TABLES = ['property_capacity_policy_versions', 'property_capacity_coverage_revisions', 'property_capacity_boundaries', 'property_capacity_windows'];

    public function test_authority_is_unbound_and_empty_authorized_selection_is_unknown(): void
    {
        $this->assertFalse(app()->bound(CapacityPeriodReadAuthority::class));
        try {
            app(CapacityPeriodEvidenceReader::class);
            $this->fail('Dormant reader was resolved without explicit authority.');
        } catch (BindingResolutionException) {
            $this->assertFalse(app()->bound(CapacityPeriodReadAuthority::class));
        }
        [$company, $property] = $this->property();
        $selection = new CapacityPeriodReadSelection($company, $property, '2026-03-08', str_repeat('a', 64), [], null);
        $authority = $this->authority([$selection]);
        $this->assertNull($this->reader($authority)->read($property, '2026-03-08'));
        $this->assertSame(1, $authority->calls);
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_exact_retained_dst_windows_and_adjacent_boundary_reuse(): void
    {
        foreach ([['2026-03-08', '2026-03-09', '2026-03-10', 23], ['2026-11-01', '2026-11-02', '2026-11-03', 25]] as [$night, $next, $last, $hours]) {
            [$company, $property] = $this->property();
            [$refs, $windows] = $this->install($property, [$this->timeline($property, 'v1', 1, $night, $last)], [$night, $next]);
            $a = $this->selection($company, $property, $night, $refs, $windows[0]->digest);
            $b = $this->selection($company, $property, $next, $refs, $windows[1]->digest);
            $authority = $this->authority([$a, $a, $b, $b]);
            $reader = $this->reader($authority);
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $first = $reader->read($property, $night);
                $second = $reader->read($property, $next);
                $queries = array_column(DB::getQueryLog(), 'query');
            } finally {
                DB::disableQueryLog();
            }
            $gates = array_keys(array_filter($queries, fn ($q) => str_contains($q, 'from "properties"') && str_contains($q, 'for no key update')));
            $evidence = array_keys(array_filter($queries, fn ($q) => str_contains($q, 'property_capacity_')));
            $this->assertCount(2, $gates);
            $this->assertNotEmpty($evidence);
            $this->assertLessThan(min($evidence), $gates[0]);
            $this->assertSame([], array_values(array_filter($queries, fn ($q) => preg_match('/^\s*(insert|update|delete|truncate)\b/i', $q))));
            $this->assertNotNull($first);
            $this->assertNotNull($second);
            $this->assertSame($hours * 3600, $first->elapsedSeconds);
            $this->assertSame($next, $first->exclusiveEndDate);
            $this->assertSame($first->endUtc, $second->startUtc);
            $this->assertSame($first->endBoundaryDigest, $second->startBoundaryDigest);
            $this->assertSame($windows[0]->digest, $first->windowDigest);
            $this->assertSame($property, $first->propertyId);
            $this->assertSame($night, $first->night);
            $this->assertSame(4, $authority->calls);
            $this->assertSame(['propertyId','night','exclusiveEndDate','startUtc','endUtc','elapsedSeconds','startBoundaryDigest','endBoundaryDigest','windowDigest'], array_keys(get_object_vars($first)));
            $this->assertSame(2, DB::table(self::TABLES[3])->where('property_id', $property)->count());
        }
    }

    public function test_exact_cross_version_shared_endpoint_and_unselected_policy_denial(): void
    {
        [$company, $property] = $this->property();
        $night = '2026-06-01';
        $next = '2026-06-02';
        $versions = [$this->timeline($property, 'v1', 1, $night, $next), $this->timeline($property, 'v2', 2, $next, '2026-06-04')];
        [$refs, $windows] = $this->install($property, $versions, [$night, $next]);
        $selection = $this->selection($company, $property, $night, $refs, $windows[0]->digest);
        $r = $this->reader($this->authority([$selection, $selection]))->read($property, $night);
        $this->assertNotNull($r);
        $this->assertSame(86400, $r->elapsedSeconds);
        $this->assertSame($windows[0]->end->digest, $windows[1]->start->digest);
        $this->assertSame('v2', $windows[0]->end->versionId);
        $incomplete = $this->selection($company, $property, $night, [$refs[0]], $windows[0]->digest);
        $this->assertNull($this->reader($this->authority([$incomplete, $incomplete]))->read($property, $night));
        $wrong = $this->selection($company, $property, $night, array_reverse($refs), $windows[0]->digest);
        $this->assertNull($this->reader($this->authority([$wrong, $wrong]))->read($property, $night));
    }

    public function test_denial_before_evidence_queries_and_changed_post_gate_selection(): void
    {
        [$company, $property] = $this->property();
        [, $foreign] = $this->property();
        $night = '2026-03-08';
        [$refs, $windows] = $this->install($property, [$this->timeline($property, 'v1', 1, $night, '2026-03-10')], [$night]);
        $s = $this->selection($company, $property, $night, $refs, $windows[0]->digest);
        $changed = new CapacityPeriodReadSelection($company, $property, $night, str_repeat('b', 64), $refs, $windows[0]->digest);
        $foreignCompany = $this->selection((string) Str::ulid(), $property, $night, $refs, $windows[0]->digest);
        foreach ([
            [$property, $night, $this->authority([new AuthorizationException('Denied')]), 1],
            [$foreign, $night, $this->authority([$s]), 1],
            [$property, '2026-03-09', $this->authority([$s]), 1],
            [$property, $night, $this->authority([$foreignCompany]), 1],
            [$property, $night, $this->authority([$s, $changed]), 2],
            [$property, $night, $this->authority([$s, new AuthorizationException('Denied')]), 2],
        ] as [$id, $date, $authority, $calls]) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $this->reader($authority)->read($id, $date);
                $this->fail('Unauthorized read accepted.');
            } catch (AuthorizationException) {
                $this->assertSame($calls, $authority->calls);
                $queries = array_column(DB::getQueryLog(), 'query');
                $this->assertSame([], array_values(array_filter($queries, fn ($q) => str_contains($q, 'property_capacity_'))));
            } finally {
                DB::disableQueryLog();
            }
        }
        DB::table('properties')->where('id', $property)->update(['is_active' => false]);
        $this->assertDenied($property, $night, $this->authority([$s]));
        DB::table('properties')->where('id', $property)->update(['is_active' => true]);
        DB::table('companies')->where('id', $company)->update(['is_active' => false]);
        $this->assertDenied($property, $night, $this->authority([$s]));
    }

    public function test_malformed_dates_and_missing_or_mismatched_evidence_fail_closed(): void
    {
        $auth = $this->authority([]);
        foreach (['2026-02-30', '0000-01-01', '9999-12-31', '2026-3-08', 'infinity'] as $date) {
            $this->assertNull($this->reader($auth)->read('not-used', $date));
        }
        $this->assertSame(0, $auth->calls);
        foreach (['missing_window', 'missing_boundary', 'incorrect_window', 'incorrect_boundary', 'incorrect_version', 'incorrect_coverage', 'stale_rules', 'extra_coverage'] as $fault) {
            [$company, $property] = $this->property();
            $night = '2026-03-08';
            [$refs, $windows] = $this->install($property, [$this->timeline($property, 'v1', 1, $night, '2026-03-10')], [$night], $fault);
            $s = $this->selection($company, $property, $night, $refs, $windows[0]->digest);
            $this->assertNull($this->reader($this->authority([$s, $s]))->read($property, $night), $fault);
        }
        [$company, $property] = $this->property();
        $night = '2026-03-08';
        [$refs, $windows] = $this->install($property, [$this->timeline($property, 'v1', 1, $night, '2026-03-10')], [$night]);
        $s = $this->selection($company, $property, $night, $refs, str_repeat('f', 64));
        $this->assertNull($this->reader($this->authority([$s, $s]))->read($property, $night));
        $refs[0]['coverage_id'] = 'not-selected';
        $s = $this->selection($company, $property, $night, $refs, $windows[0]->digest);
        $this->assertNull($this->reader($this->authority([$s, $s]))->read($property, $night));
    }

    private function reader(CapacityPeriodReadAuthority $authority): CapacityPeriodEvidenceReader
    {
        return new CapacityPeriodEvidenceReader($authority, new CapacityPeriodResolver());
    }

    private function authority(array $sequence): CapacityPeriodReadAuthority
    {
        return new class($sequence) implements CapacityPeriodReadAuthority {
            public int $calls = 0;

            public function __construct(private array $sequence) {}

            public function select(string $propertyId, string $night): CapacityPeriodReadSelection
            {
                $next = $this->sequence[$this->calls++] ?? throw new \RuntimeException('Unexpected authority call.');
                if ($next instanceof AuthorizationException) {
                    throw $next;
                }

                return $next;
            }
        };
    }

    private function assertDenied(string $property, string $date, CapacityPeriodReadAuthority $authority): void
    {
        try {
            $this->reader($authority)->read($property, $date);
            $this->fail('Inactive scope was accepted.');
        } catch (AuthorizationException) {
            $this->assertSame(1, $authority->calls);
        }
    }

    private function property(): array
    {
        $company = (string) Str::ulid();
        $property = (string) Str::ulid();
        DB::table('companies')->insert(['id' => $company, 'name' => 'Synthetic Company', 'slug' => strtolower($company), 'is_active' => true]);
        DB::table('properties')->insert(['id' => $property, 'company_id' => $company, 'name' => 'Synthetic Property',
            'slug' => strtolower($property), 'code' => substr($property, -8), 'is_active' => true]);

        return [$company, $property];
    }

    private function timeline(string $property, string $id, int $revision, string $first, string $last): array
    {
        $zone = 'America/New_York';
        $rules = (new CapacityPeriodResolver())->rules($zone, $first, $last);

        return ['property_id' => $property, 'id' => $id, 'revision' => $revision, 'effective_date' => $first, 'zone' => $zone,
            'anchor' => '00:00:00', 'coverage_first' => $first, 'coverage_last' => $last,
            'coverage_id' => 'coverage-'.$id, 'coverage_revision' => 1, 'rules_digest' => $rules,
            'approval_ref' => 'synthetic-only', 'coverage_approval_ref' => 'synthetic-coverage-only'];
    }

    private function selection(string $company, string $property, string $night, array $refs, string $digest): CapacityPeriodReadSelection
    {
        return new CapacityPeriodReadSelection($company, $property, $night, str_repeat('a', 64), $refs, $digest);
    }

    private function install(string $property, array $timeline, array $nights, ?string $fault = null): array
    {
        $resolver = new CapacityPeriodResolver();
        $windows = array_map(fn ($night) => $resolver->resolve($property, $night, $timeline), $nights);
        $refs = [];
        $coverageRows = [];
        $p = ['recorded_by' => 'synthetic-actor', 'recorded_at' => '2026-01-01T00:00:00Z'];
        foreach ($timeline as $v) {
            $digest = $this->digest(['capacity-version-v1', $property, $v['id'], $v['revision'], $v['effective_date'], $v['zone'], $v['anchor'], $v['approval_ref']]);
            if ($fault === 'incorrect_version') {
                $digest = str_repeat('e', 64);
            }
            DB::table(self::TABLES[0])->insert($p + ['property_id' => $property, 'id' => $v['id'], 'revision' => $v['revision'],
                'effective_date' => $v['effective_date'], 'zone_name' => $v['zone'], 'local_anchor' => $v['anchor'],
                'approval_ref' => $v['approval_ref'], 'version_digest' => $digest]);
            $rules = $fault === 'stale_rules' ? str_repeat('f', 64) : $v['rules_digest'];
            $cd = $this->digest(['capacity-coverage-v1', $digest, $v['coverage_id'], $v['coverage_revision'],
                $v['coverage_first'], $v['coverage_last'], $rules, $v['coverage_approval_ref']]);
            if ($fault === 'incorrect_coverage') {
                $cd = str_repeat('d', 64);
            }
            $coverage = $p + ['property_id' => $property, 'id' => $v['coverage_id'], 'policy_id' => $v['id'],
                'version_digest' => $digest, 'effective_date' => $v['effective_date'], 'local_anchor' => $v['anchor'],
                'revision' => $v['coverage_revision'], 'first_boundary_date' => $v['coverage_first'], 'last_boundary_date' => $v['coverage_last'],
                'rule_digest' => $rules, 'coverage_digest' => $cd, 'approval_ref' => $v['coverage_approval_ref']];
            DB::table(self::TABLES[1])->insert($coverage);
            if ($fault === 'extra_coverage') {
                DB::table(self::TABLES[1])->insert(array_replace($coverage, ['id' => 'additional', 'revision' => 2]));
            }
            $coverageRows[$v['coverage_id']] = $coverage;
            $refs[] = ['version_id' => $v['id'], 'version_digest' => $digest, 'coverage_id' => $v['coverage_id'], 'coverage_digest' => $cd];
        }
        $boundaries = [];
        foreach ($windows as $w) {
            $this->assertNotNull($w);
            foreach ([$w->start, $w->end] as $b) {
                if ($fault === 'missing_boundary' && $b === $w->end) {
                    continue;
                }
                if (isset($boundaries[$b->date])) {
                    continue;
                }
                $c = $coverageRows[$b->coverageId];
                $row = $p + ['property_id' => $property, 'date_label' => $b->date, 'policy_id' => $b->versionId,
                    'version_digest' => $c['version_digest'], 'coverage_id' => $b->coverageId, 'coverage_digest' => $c['coverage_digest'],
                    'first_boundary_date' => $c['first_boundary_date'], 'last_boundary_date' => $c['last_boundary_date'],
                    'rule_digest' => $c['rule_digest'], 'local_anchor' => $b->localAnchor, 'offset_seconds' => $b->offsetSeconds,
                    'utc_instant' => $b->utc, 'evidence_digest' => $fault === 'incorrect_boundary' ? str_repeat('c', 64) : $b->digest];
                DB::table(self::TABLES[2])->insert($row);
                $boundaries[$b->date] = $row;
            }
            if (in_array($fault, ['missing_window', 'missing_boundary'], true)) {
                continue;
            }
            DB::table(self::TABLES[3])->insert($p + ['property_id' => $property, 'night_date' => $w->start->date,
                'end_date' => $w->end->date, 'start_coverage_last' => $coverageRows[$w->start->coverageId]['last_boundary_date'],
                'start_utc' => $w->start->utc, 'end_utc' => $w->end->utc,
                'start_boundary_digest' => $boundaries[$w->start->date]['evidence_digest'],
                'end_boundary_digest' => $boundaries[$w->end->date]['evidence_digest'],
                'evidence_digest' => $fault === 'incorrect_window' ? str_repeat('b', 64) : $w->digest]);
        }

        return [$refs, $windows];
    }

    private function digest(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
