<?php

namespace Tests\Postgres\Foundation;

use Modules\Foundation\Property\Services\CapacityPeriodResolver;
use Tests\PostgresTestCase;

class CapacityPeriodResolverTest extends PostgresTestCase
{
    private CapacityPeriodResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new CapacityPeriodResolver();
    }

    private function version(string $zone, string $anchor, string $first, string $last, int $revision = 1): array
    {
        return [
            'property_id' => 'fixture-P', 'id' => 'fixture-version-'.$revision,
            'revision' => $revision, 'effective_date' => $first,
            'zone' => $zone, 'anchor' => $anchor, 'coverage_first' => $first,
            'coverage_last' => $last, 'rules_digest' => $this->resolver->rules($zone, $first, $last),
            'approval_ref' => 'synthetic-reference-only', 'coverage_id' => 'coverage-'.$revision,
            'coverage_revision' => 1, 'coverage_approval_ref' => 'synthetic-coverage-reference-only',
        ];
    }

    public function test_unique_boundary_contiguity_provenance_and_no_departure_night(): void
    {
        $v = $this->version('Asia/Makassar', '18:00:31', '2026-12-01', '2026-12-03');
        $one = $this->resolver->resolve('fixture-P', '2026-12-01', [$v]);
        $two = $this->resolver->resolve('fixture-P', '2026-12-02', [$v]);
        $this->assertNotNull($one);
        $this->assertNotNull($two);
        $this->assertSame('2026-12-01T10:00:31Z', $one->start->utc);
        $this->assertSame(28800, $one->start->offsetSeconds);
        $this->assertSame(86400, $one->elapsedSeconds);
        $this->assertSame($one->end->digest, $two->start->digest);
        $this->assertEquals($one->end, $two->start);
        $this->assertSame($v['rules_digest'], $one->start->ruleDigest);
        $this->assertSame($v['coverage_id'], $one->start->coverageId);
        $this->assertNotSame($one->start->coverageDigest, $one->start->versionDigest);
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-03', [$v]));
        $this->assertSame($one->digest, $this->resolver->resolve('fixture-P', '2026-12-01', [$v])->digest);
        $this->expectException(\Error::class);
        $one->start->utc = '2026-12-01T00:00:00Z';
    }

    public function test_dst_and_non_hour_offsets_are_actual_elapsed_time(): void
    {
        foreach ([
            ['America/New_York', '2026-03-08', '2026-03-09', 82800, '2026-03-08T05:00:00Z', '2026-03-09T04:00:00Z'],
            ['America/New_York', '2026-11-01', '2026-11-02', 90000, '2026-11-01T04:00:00Z', '2026-11-02T05:00:00Z'],
            ['Australia/Lord_Howe', '2026-10-04', '2026-10-05', 84600, '2026-10-03T13:30:00Z', '2026-10-04T13:00:00Z'],
            ['Asia/Kathmandu', '2026-12-01', '2026-12-02', 86400, '2026-11-30T18:15:00Z', '2026-12-01T18:15:00Z'],
        ] as [$zone, $first, $last, $elapsed, $start, $end]) {
            $w = $this->resolver->resolve('fixture-P', $first, [$this->version($zone, '00:00', $first, $last)]);
            $this->assertNotNull($w, $zone);
            $this->assertSame($elapsed, $w->elapsedSeconds);
            $this->assertSame($start, $w->start->utc);
            $this->assertSame($end, $w->end->utc);
        }
    }

    public function test_gaps_folds_skipped_date_and_invalid_exclusive_end_are_unknown(): void
    {
        foreach ([
            ['America/New_York', '02:30', '2026-03-08', '2026-03-09'],
            ['America/New_York', '02:30', '2026-03-07', '2026-03-08'],
            ['America/New_York', '01:30', '2026-11-01', '2026-11-02'],
            ['America/New_York', '01:30', '2026-10-31', '2026-11-01'],
            ['Australia/Lord_Howe', '02:15', '2026-10-04', '2026-10-05'],
            ['Pacific/Apia', '00:00', '2011-12-29', '2011-12-30'],
            ['Pacific/Apia', '00:00', '2011-12-30', '2011-12-31'],
        ] as [$zone, $anchor, $first, $last]) {
            $this->assertNull($this->resolver->resolve('fixture-P', $first, [$this->version($zone, $anchor, $first, $last)]), $zone);
        }
    }

    public function test_latest_version_per_boundary_and_fail_closed_transitions(): void
    {
        $first = $this->version('Asia/Makassar', '00:00', '2027-01-10', '2027-01-11');
        $next = $this->version('Asia/Makassar', '00:00:00', '2027-01-11', '2027-01-13', 2);
        $w = $this->resolver->resolve('fixture-P', '2027-01-10', [$first, $next]);
        $following = $this->resolver->resolve('fixture-P', '2027-01-11', [$first, $next]);
        $this->assertNotNull($w);
        $this->assertNotNull($following);
        $this->assertSame($first['id'], $w->start->versionId);
        $this->assertSame($next['id'], $w->end->versionId);
        $this->assertSame($w->end->digest, $following->start->digest);
        $this->assertNotSame($w->start->versionDigest, $w->end->versionDigest);

        foreach ([
            ['Pacific/Honolulu', '00:00', 'Pacific/Kiritimati', '00:00'], // equal UTC
            ['Pacific/Honolulu', '23:00', 'Pacific/Kiritimati', '00:00'], // reversed
            ['Pacific/Kiritimati', '00:00', 'Pacific/Honolulu', '00:00'], // 48h
            ['Asia/Makassar', '00:00', 'Asia/Makassar', '01:00'], // unusual anchor change
        ] as [$zone1, $anchor1, $zone2, $anchor2]) {
            $this->assertNull($this->resolver->resolve('fixture-P', '2027-01-10', [
                $this->version($zone1, $anchor1, '2027-01-10', '2027-01-11'),
                $this->version($zone2, $anchor2, '2027-01-11', '2027-01-13', 2),
            ]));
        }
    }

    public function test_unknown_missing_stale_invalid_or_conflicting_inputs(): void
    {
        $v = $this->version('UTC', '00:00', '2026-12-01', '2026-12-03');
        $this->assertNotNull($this->resolver->resolve('fixture-P', '2026-12-01', [$v]));
        foreach (['2026-02-30', '2026-2-01', ' 2026-12-01', '0000-12-01', '9999-12-31', '2026-11-30'] as $date) {
            $this->assertNull($this->resolver->resolve('fixture-P', $date, [$v]));
        }
        $this->assertNull($this->resolver->resolve('foreign-P', '2026-12-01', [$v]));
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-01', []));
        foreach ([
            ['zone' => '+08:00'], ['zone' => 'EST'], ['zone' => 'US/Eastern'],
            ['anchor' => '24:00'], ['anchor' => '1:00'], ['anchor' => '12:00:60'],
            ['rules_digest' => str_repeat('0', 64)], ['approval_ref' => ''],
            ['revision' => '1'], ['coverage_revision' => 0], ['coverage_approval_ref' => ''],
            ['id' => "\xFF"], ['coverage_first' => '2026-11-30'],
            ['coverage_last' => '2026-12-01'], ['effective_date' => '2026-12-02'],
        ] as $change) {
            $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-01', [array_replace($v, $change)]));
        }
        $next = $this->version('UTC', '00:00', '2026-12-02', '2026-12-04', 2);
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-01', [$v, $next])); // contradictory horizon
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-01', [$next, $v])); // disordered timeline
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-01', [$v, $v]));
        $first = $this->version('UTC', '00:00', '2026-12-01', '2026-12-02');
        $gap = $this->version('UTC', '00:00', '2026-12-03', '2026-12-04', 2);
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-02', [$first, $gap]));
        $this->assertNull($this->resolver->resolve('fixture-P', '2026-12-01', [$first, array_replace($next, ['rules_digest' => str_repeat('a', 64)])]));
    }
}
