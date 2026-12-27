<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Empty PostgreSQL evidence foundation. No writer, policy approval, permission,
 * backfill, default or integration is introduced by this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE property_capacity_policy_versions (
                property_id char(26) NOT NULL REFERENCES properties(id) ON DELETE RESTRICT,
                id varchar(100) NOT NULL CHECK (btrim(id) <> ''),
                revision integer NOT NULL CHECK (revision > 0),
                effective_date date NOT NULL CHECK (effective_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                zone_name varchar(100) NOT NULL CHECK (btrim(zone_name) <> ''),
                local_anchor time NOT NULL CHECK (local_anchor < time '24:00:00' AND extract(second FROM local_anchor) = trunc(extract(second FROM local_anchor))),
                approval_ref text NOT NULL CHECK (btrim(approval_ref) <> ''),
                version_digest char(64) NOT NULL CHECK (version_digest ~ '^[0-9a-f]{64}$'),
                recorded_by varchar(100) NOT NULL CHECK (btrim(recorded_by) <> ''),
                recorded_at timestamptz NOT NULL CHECK (isfinite(recorded_at)),
                PRIMARY KEY (property_id, id),
                UNIQUE (property_id, revision),
                UNIQUE (property_id, effective_date),
                UNIQUE (property_id, id, version_digest, effective_date, local_anchor)
            );

            CREATE TABLE property_capacity_coverage_revisions (
                property_id char(26) NOT NULL,
                id varchar(100) NOT NULL CHECK (btrim(id) <> ''),
                policy_id varchar(100) NOT NULL,
                version_digest char(64) NOT NULL,
                effective_date date NOT NULL CHECK (effective_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                local_anchor time NOT NULL CHECK (local_anchor < time '24:00:00' AND extract(second FROM local_anchor) = trunc(extract(second FROM local_anchor))),
                revision integer NOT NULL CHECK (revision > 0),
                first_boundary_date date NOT NULL CHECK (first_boundary_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                last_boundary_date date NOT NULL CHECK (last_boundary_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                rule_digest char(64) NOT NULL CHECK (rule_digest ~ '^[0-9a-f]{64}$'),
                approval_ref text NOT NULL CHECK (btrim(approval_ref) <> ''),
                coverage_digest char(64) NOT NULL CHECK (coverage_digest ~ '^[0-9a-f]{64}$'),
                recorded_by varchar(100) NOT NULL CHECK (btrim(recorded_by) <> ''),
                recorded_at timestamptz NOT NULL CHECK (isfinite(recorded_at)),
                CHECK (first_boundary_date >= effective_date AND last_boundary_date > first_boundary_date),
                PRIMARY KEY (property_id, id),
                UNIQUE (property_id, policy_id, revision),
                UNIQUE (property_id, id, policy_id, version_digest, local_anchor,
                    first_boundary_date, last_boundary_date, rule_digest, coverage_digest),
                FOREIGN KEY (property_id, policy_id, version_digest, effective_date, local_anchor)
                    REFERENCES property_capacity_policy_versions(property_id, id, version_digest, effective_date, local_anchor)
                    ON DELETE RESTRICT
            );

            CREATE TABLE property_capacity_boundaries (
                property_id char(26) NOT NULL,
                date_label date NOT NULL CHECK (date_label BETWEEN date '0001-01-01' AND date '9999-12-31'),
                policy_id varchar(100) NOT NULL,
                version_digest char(64) NOT NULL,
                coverage_id varchar(100) NOT NULL,
                coverage_digest char(64) NOT NULL,
                first_boundary_date date NOT NULL CHECK (first_boundary_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                last_boundary_date date NOT NULL CHECK (last_boundary_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                rule_digest char(64) NOT NULL,
                local_anchor time NOT NULL CHECK (local_anchor < time '24:00:00' AND extract(second FROM local_anchor) = trunc(extract(second FROM local_anchor))),
                offset_seconds integer NOT NULL CHECK (offset_seconds > -86400 AND offset_seconds < 86400),
                utc_instant timestamptz NOT NULL CHECK (isfinite(utc_instant) AND utc_instant >= timestamptz '0001-01-01 00:00:00+00'
                    AND utc_instant < timestamptz '10000-01-01 00:00:00+00' AND date_trunc('second', utc_instant) = utc_instant),
                evidence_digest char(64) NOT NULL CHECK (evidence_digest ~ '^[0-9a-f]{64}$'),
                recorded_by varchar(100) NOT NULL CHECK (btrim(recorded_by) <> ''),
                recorded_at timestamptz NOT NULL CHECK (isfinite(recorded_at)),
                CHECK (date_label BETWEEN first_boundary_date AND last_boundary_date),
                CHECK ((utc_instant AT TIME ZONE 'UTC') + offset_seconds * interval '1 second'
                    = date_label + local_anchor),
                PRIMARY KEY (property_id, date_label),
                UNIQUE (property_id, date_label, evidence_digest, utc_instant),
                UNIQUE (property_id, date_label, evidence_digest, utc_instant, last_boundary_date),
                FOREIGN KEY (property_id, coverage_id, policy_id, version_digest, local_anchor,
                    first_boundary_date, last_boundary_date, rule_digest, coverage_digest)
                    REFERENCES property_capacity_coverage_revisions(property_id, id, policy_id, version_digest, local_anchor,
                    first_boundary_date, last_boundary_date, rule_digest, coverage_digest) ON DELETE RESTRICT
            );

            CREATE TABLE property_capacity_windows (
                property_id char(26) NOT NULL,
                night_date date NOT NULL CHECK (night_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                end_date date NOT NULL CHECK (end_date BETWEEN date '0001-01-01' AND date '9999-12-31'),
                start_coverage_last date NOT NULL CHECK (start_coverage_last BETWEEN date '0001-01-01' AND date '9999-12-31'),
                start_boundary_digest char(64) NOT NULL,
                end_boundary_digest char(64) NOT NULL,
                start_utc timestamptz NOT NULL CHECK (isfinite(start_utc) AND start_utc >= timestamptz '0001-01-01 00:00:00+00'
                    AND start_utc < timestamptz '10000-01-01 00:00:00+00' AND date_trunc('second', start_utc) = start_utc),
                end_utc timestamptz NOT NULL CHECK (isfinite(end_utc) AND end_utc >= timestamptz '0001-01-01 00:00:00+00'
                    AND end_utc < timestamptz '10000-01-01 00:00:00+00' AND date_trunc('second', end_utc) = end_utc),
                evidence_digest char(64) NOT NULL CHECK (evidence_digest ~ '^[0-9a-f]{64}$'),
                recorded_by varchar(100) NOT NULL CHECK (btrim(recorded_by) <> ''),
                recorded_at timestamptz NOT NULL CHECK (isfinite(recorded_at)),
                CHECK (end_date = night_date + 1 AND end_utc > start_utc AND end_date <= start_coverage_last),
                PRIMARY KEY (property_id, night_date),
                FOREIGN KEY (property_id, night_date, start_boundary_digest, start_utc, start_coverage_last)
                    REFERENCES property_capacity_boundaries(property_id, date_label, evidence_digest, utc_instant, last_boundary_date) ON DELETE RESTRICT,
                FOREIGN KEY (property_id, end_date, end_boundary_digest, end_utc)
                    REFERENCES property_capacity_boundaries(property_id, date_label, evidence_digest, utc_instant) ON DELETE RESTRICT
            );

            -- Laravel migrate:fresh drops tables but can retain this function.
            CREATE OR REPLACE FUNCTION fn_capacity_period_evidence_immutable()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Capacity-period evidence is append-only' USING ERRCODE = '23514';
            END;
            $$;
            CREATE TRIGGER capacity_policy_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON property_capacity_policy_versions
                FOR EACH STATEMENT EXECUTE FUNCTION fn_capacity_period_evidence_immutable();
            CREATE TRIGGER capacity_coverage_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON property_capacity_coverage_revisions
                FOR EACH STATEMENT EXECUTE FUNCTION fn_capacity_period_evidence_immutable();
            CREATE TRIGGER capacity_boundary_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON property_capacity_boundaries
                FOR EACH STATEMENT EXECUTE FUNCTION fn_capacity_period_evidence_immutable();
            CREATE TRIGGER capacity_window_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON property_capacity_windows
                FOR EACH STATEMENT EXECUTE FUNCTION fn_capacity_period_evidence_immutable();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Do not destroy retained evidence during a future rollback.
        DB::unprepared(<<<'SQL'
            LOCK TABLE property_capacity_policy_versions, property_capacity_coverage_revisions,
                property_capacity_boundaries, property_capacity_windows IN ACCESS EXCLUSIVE MODE;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM property_capacity_policy_versions)
                    OR EXISTS (SELECT 1 FROM property_capacity_coverage_revisions)
                    OR EXISTS (SELECT 1 FROM property_capacity_boundaries)
                    OR EXISTS (SELECT 1 FROM property_capacity_windows) THEN
                    RAISE EXCEPTION 'Retained capacity-period evidence prevents rollback' USING ERRCODE = '23514';
                END IF;
            END;
            $$;
            DROP TABLE property_capacity_windows, property_capacity_boundaries,
                property_capacity_coverage_revisions, property_capacity_policy_versions;
            DROP FUNCTION fn_capacity_period_evidence_immutable();
            SQL);
    }
};
