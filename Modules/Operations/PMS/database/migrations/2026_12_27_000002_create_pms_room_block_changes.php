<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_blocks', function (Blueprint $table) {
            $table->unique(['property_id', 'id'], 'pms_room_blocks_property_identity');
        });
        Schema::create('pms_room_block_changes', function (Blueprint $table) {
            $table->char('property_id', 26);
            $table->unsignedBigInteger('revision');
            $table->char('block_id', 26);
            $table->string('operation', 30);
            $table->json('before_state')->nullable();
            $table->json('after_state');
            $table->char('actor_id', 26);
            $table->dateTimeTz('recorded_at');
            $table->primary(['property_id', 'revision']);
            $table->index(['property_id', 'block_id', 'revision'], 'pms_room_block_changes_chain');
            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign(['property_id', 'block_id'], 'pms_room_block_changes_scoped_block')
                ->references(['property_id', 'id'])->on('room_blocks')->restrictOnDelete();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE pms_room_block_changes
                    ADD CONSTRAINT pms_room_block_changes_revision CHECK (revision > 0),
                    ADD CONSTRAINT pms_room_block_changes_operation CHECK (
                        operation IN ('create', 'update', 'release', 'expire', 'expire_overdue')
                        AND ((operation = 'create' AND before_state IS NULL)
                            OR (operation <> 'create' AND before_state IS NOT NULL))
                    );
                CREATE OR REPLACE FUNCTION fn_pms_room_block_changes_immutable()
                RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'PMS observed room-block history is append-only' USING ERRCODE = '23514';
                END;
                $$;
                CREATE TRIGGER pms_room_block_changes_immutable
                    BEFORE UPDATE OR DELETE OR TRUNCATE ON pms_room_block_changes
                    FOR EACH STATEMENT EXECUTE FUNCTION fn_pms_room_block_changes_immutable();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Serialize the emptiness check with appends before removing evidence objects.
            DB::statement('LOCK TABLE pms_room_block_changes IN ACCESS EXCLUSIVE MODE');
        }
        if (DB::table('pms_room_block_changes')->exists()) {
            throw new RuntimeException('Cannot discard retained PMS room-block observations.');
        }
        Schema::drop('pms_room_block_changes');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION fn_pms_room_block_changes_immutable()');
        }
        Schema::table('room_blocks', function (Blueprint $table) {
            $table->dropUnique('pms_room_blocks_property_identity');
        });
    }
};
