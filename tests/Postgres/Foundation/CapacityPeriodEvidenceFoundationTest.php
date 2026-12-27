<?php

namespace Tests\Postgres\Foundation;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Foundation\Property\Services\CapacityPeriodResolver;
use Tests\PostgresTestCase;

class CapacityPeriodEvidenceFoundationTest extends PostgresTestCase
{
    use DatabaseMigrations;

    private const TABLES = ['property_capacity_policy_versions', 'property_capacity_coverage_revisions',
        'property_capacity_boundaries', 'property_capacity_windows'];

    public function test_empty_migration_reapply_and_retained_evidence_guards(): void
    {
        $migration = require base_path('Modules/Foundation/Property/database/migrations/2026_12_27_000001_create_capacity_period_evidence_foundation.php');
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertSame(0, DB::table($table)->count());
        }
        DB::transaction(fn () => $migration->down());
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        DB::transaction(fn () => $migration->up());

        // PostgreSQL migrate:fresh drops the tables/triggers but retains
        // standalone SQL functions. Simulate that exact residue while empty.
        DB::transaction(function () use ($migration): void {
            DB::unprepared('DROP TABLE property_capacity_windows, property_capacity_boundaries,
                property_capacity_coverage_revisions, property_capacity_policy_versions');
            $this->assertNotNull(DB::selectOne("SELECT to_regprocedure('fn_capacity_period_evidence_immutable()') AS fn")->fn);
            $migration->up();
        });
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertSame(0, DB::table($table)->count());
        }


        // Real PG foreign keys/checks/triggers exercised with synthetic rows
        // in a rollback-only transaction. No actual authorizing writer exists.
        DB::beginTransaction();
        try {
            $property = (string) Str::ulid();
            $foreign = (string) Str::ulid();
            $company = (string) Str::ulid();
            DB::table('companies')->insert(['id' => $company, 'name' => 'Fixture', 'slug' => 'capacity-fixture']);
            foreach ([$property, $foreign] as $i => $id) {
                DB::table('properties')->insert(['id' => $id, 'company_id' => $company,
                    'name' => 'Fixture '.$i, 'slug' => 'capacity-fixture-'.$i, 'code' => 'fix-'.$i]);
            }

            $r = new CapacityPeriodResolver();
            $v = ['property_id' => $property, 'id' => 'fixture-v1', 'revision' => 1,
                'effective_date' => '2026-03-08', 'zone' => 'America/New_York', 'anchor' => '00:00',
                'coverage_first' => '2026-03-08', 'coverage_last' => '2026-03-10',
                'coverage_id' => 'fixture-c1', 'coverage_revision' => 1,
                'rules_digest' => $r->rules('America/New_York', '2026-03-08', '2026-03-10'),
                'approval_ref' => 'synthetic-only', 'coverage_approval_ref' => 'synthetic-coverage-only'];
            $w = $r->resolve($property, '2026-03-08', [$v]);
            $w2 = $r->resolve($property, '2026-03-09', [$v]);
            $this->assertNotNull($w);
            $this->assertNotNull($w2);
            $provenance = ['recorded_by' => 'fixture-actor', 'recorded_at' => '2026-01-01T00:00:00Z'];
            $version = $provenance + ['property_id' => $property, 'id' => $v['id'], 'revision' => 1,
                'effective_date' => $v['effective_date'], 'zone_name' => $v['zone'],
                'local_anchor' => $w->start->localAnchor, 'approval_ref' => $v['approval_ref'],
                'version_digest' => $w->start->versionDigest];
            foreach (['infinity', '-infinity', '10000-01-01', '0001-01-01 BC'] as $invalidDate) {
                $this->reject(fn () => DB::table(self::TABLES[0])->insert(array_replace($version, ['effective_date' => $invalidDate])), '23514');
            }
            $this->reject(fn () => DB::table(self::TABLES[0])->insert(array_replace($version, ['recorded_at' => 'infinity'])), '23514');
            $this->reject(fn () => DB::table(self::TABLES[0])->insert(array_replace($version, ['local_anchor' => '00:00:00.5'])), '23514');
            DB::table(self::TABLES[0])->insert($version);
            $this->reject(fn () => DB::table(self::TABLES[0])->insert(array_replace($version, ['id' => 'duplicate'])), '23505');
            $coverage = $provenance + ['property_id' => $property, 'id' => $v['coverage_id'],
                'policy_id' => $v['id'], 'version_digest' => $w->start->versionDigest,
                'effective_date' => $v['effective_date'], 'local_anchor' => $w->start->localAnchor,
                'revision' => 1, 'first_boundary_date' => $v['coverage_first'], 'last_boundary_date' => $v['coverage_last'],
                'rule_digest' => $v['rules_digest'], 'coverage_digest' => $w->start->coverageDigest,
                'approval_ref' => $v['coverage_approval_ref']];
            $this->reject(fn () => DB::table(self::TABLES[1])->insert(array_replace($coverage, ['property_id' => $foreign])), '23503');
            $this->reject(fn () => DB::table(self::TABLES[1])->insert(array_replace($coverage, ['last_boundary_date' => '2026-03-08'])), '23514');
            $this->reject(fn () => DB::table(self::TABLES[1])->insert(array_replace($coverage, ['last_boundary_date' => 'infinity'])), '23514');
            $this->reject(fn () => DB::table(self::TABLES[1])->insert(array_replace($coverage, ['last_boundary_date' => '10000-01-01'])), '23514');
            DB::table(self::TABLES[1])->insert($coverage);

            foreach ([$w->start, $w->end, $w2->end] as $b) {
                $boundary = $provenance + ['property_id' => $property, 'date_label' => $b->date,
                    'policy_id' => $b->versionId, 'version_digest' => $b->versionDigest,
                    'coverage_id' => $b->coverageId, 'coverage_digest' => $b->coverageDigest,
                    'first_boundary_date' => $v['coverage_first'], 'last_boundary_date' => $v['coverage_last'],
                    'rule_digest' => $b->ruleDigest, 'local_anchor' => $b->localAnchor,
                    'offset_seconds' => $b->offsetSeconds, 'utc_instant' => $b->utc, 'evidence_digest' => $b->digest];
                $this->reject(fn () => DB::table(self::TABLES[2])->insert(array_replace($boundary, ['property_id' => $foreign])), '23503');
                $this->reject(fn () => DB::table(self::TABLES[2])->insert(array_replace($boundary, ['offset_seconds' => $b->offsetSeconds + 1])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[2])->insert(array_replace($boundary, ['coverage_digest' => str_repeat('a', 64)])), '23503');
                $this->reject(fn () => DB::table(self::TABLES[2])->insert(array_replace($boundary, ['utc_instant' => 'infinity'])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[2])->insert(array_replace($boundary, ['utc_instant' => str_replace('Z', '.5Z', $b->utc)])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[2])->insert(array_replace($boundary, ['date_label' => '10000-01-01'])), '23514');
                DB::table(self::TABLES[2])->insert($boundary);
                $this->reject(fn () => DB::table(self::TABLES[2])->insert($boundary), '23505');
            }
            foreach ([$w, $w2] as $window) {
                $record = $provenance + ['property_id' => $property, 'night_date' => $window->start->date,
                    'end_date' => $window->end->date, 'start_coverage_last' => $v['coverage_last'], 'start_boundary_digest' => $window->start->digest,
                    'end_boundary_digest' => $window->end->digest, 'start_utc' => $window->start->utc,
                    'end_utc' => $window->end->utc, 'evidence_digest' => $window->digest];
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['property_id' => $foreign])), '23503');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['end_date' => $window->start->date])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['end_utc' => $record['start_utc']])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['start_coverage_last' => $record['night_date']])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['start_coverage_last' => '2026-03-11'])), '23503');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['end_boundary_digest' => str_repeat('b', 64)])), '23503');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['end_utc' => 'infinity'])), '23514');
                $this->reject(fn () => DB::table(self::TABLES[3])->insert(array_replace($record, ['end_date' => 'infinity'])), '23514');
                DB::table(self::TABLES[3])->insert($record);
            }
            $this->assertSame(3, DB::table(self::TABLES[2])->count());
            $rows = DB::table(self::TABLES[3])->orderBy('night_date')->get();
            $this->assertCount(2, $rows);
            $this->assertSame($rows[0]->end_boundary_digest, $rows[1]->start_boundary_digest);
            $this->assertSame($rows[0]->end_utc, $rows[1]->start_utc);
            foreach (self::TABLES as $table) {
                $this->reject(fn () => DB::table($table)->update(['recorded_by' => 'tampered']), '23514');
                $this->reject(fn () => DB::table($table)->delete(), '23514');
                $this->reject(fn () => DB::statement("TRUNCATE TABLE {$table} CASCADE"), '23514');
            }
            $this->reject(fn () => $migration->down(), '23514');
            $this->assertSame(2, DB::table(self::TABLES[3])->count());
        } finally {
            DB::rollBack();
        }
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    private function reject(callable $action, string $state): void
    {
        try {
            DB::transaction($action);
            $this->fail("Expected SQLSTATE {$state}");
        } catch (QueryException $e) {
            $this->assertSame($state, (string) $e->getCode(), $e->getMessage());
        }
    }
}
