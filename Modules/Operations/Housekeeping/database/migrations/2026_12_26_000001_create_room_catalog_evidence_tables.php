<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('housekeeping_catalog_changes', function (Blueprint $table) {
            $table->char('property_id', 26);
            $table->unsignedBigInteger('revision');
            $table->char('room_id', 26);
            $table->string('change_kind', 20);
            $table->json('before_state')->nullable();
            $table->json('after_state');
            $table->char('actor_id', 26);
            $table->dateTimeTz('recorded_at');
            $table->primary(['property_id', 'revision']);
            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign('room_id')->references('id')->on('rooms')->restrictOnDelete();
        });
        Schema::create('housekeeping_catalog_room_types', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('property_id', 26);
            $table->string('type_code', 30);
            $table->dateTimeTz('recorded_at');
            $table->unique(['property_id', 'type_code']);
            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
        });
        Schema::create('housekeeping_catalog_certifications', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('property_id', 26);
            $table->unsignedBigInteger('revision');
            $table->date('valid_from');
            $table->date('valid_until_exclusive');
            $table->string('timezone', 100);
            $table->char('source_digest', 64);
            $table->json('snapshot');
            $table->char('actor_id', 26);
            $table->dateTimeTz('recorded_at');
            $table->unique(['property_id', 'revision', 'valid_from', 'valid_until_exclusive'], 'hk_catalog_certification_range_unique');
            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE housekeeping_catalog_certifications ADD CONSTRAINT hk_catalog_certification_valid_range CHECK (valid_from < valid_until_exclusive)');
        }
    }

    public function down(): void
    {
        foreach (['housekeeping_catalog_certifications', 'housekeeping_catalog_room_types', 'housekeeping_catalog_changes'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Cannot discard retained room catalogue evidence.');
            }
        }
        Schema::dropIfExists('housekeeping_catalog_certifications');
        Schema::dropIfExists('housekeeping_catalog_room_types');
        Schema::dropIfExists('housekeeping_catalog_changes');
    }
};
