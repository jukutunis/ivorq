<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engineering_availability_changes', function (Blueprint $table) {
            $table->char('property_id', 26);
            $table->unsignedBigInteger('revision');
            $table->char('block_id', 26);
            $table->json('before_state')->nullable();
            $table->json('after_state');
            $table->char('actor_id', 26);
            $table->dateTimeTz('recorded_at');
            $table->primary(['property_id', 'revision']);
            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign('block_id')->references('id')->on('engineering_room_availability_blocks')->restrictOnDelete();
        });
        Schema::create('engineering_availability_certifications', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('property_id', 26);
            $table->unsignedBigInteger('revision');
            $table->dateTimeTz('valid_from');
            $table->dateTimeTz('valid_until');
            $table->char('source_digest', 64);
            $table->json('snapshot');
            $table->char('actor_id', 26);
            $table->dateTimeTz('recorded_at');
            $table->unique(['property_id', 'revision', 'source_digest', 'valid_from', 'valid_until'], 'eng_availability_cert_range_unique');
            $table->foreign('property_id')->references('id')->on('properties')->restrictOnDelete();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE engineering_availability_certifications ADD CONSTRAINT eng_availability_cert_valid_range CHECK (valid_from < valid_until)');
        }
    }

    public function down(): void
    {
        foreach (['engineering_availability_certifications', 'engineering_availability_changes'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Cannot discard retained Engineering availability evidence.');
            }
        }
        Schema::dropIfExists('engineering_availability_certifications');
        Schema::dropIfExists('engineering_availability_changes');
    }
};
