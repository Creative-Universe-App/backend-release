<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retail_stores', function (Blueprint $table) {
            $table->id();
            $table->uuid('code')->unique();
            $table->string('name', 150);
            $table->char('name_key', 64)->index();
            $table->string('location', 250)->nullable();
            $table->string('official_branch_code', 60)->nullable();
            $table->char('official_code_key', 64)->nullable()->unique();
            $table->char('name_location_key', 64)->nullable()->unique();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
        Schema::create('retail_store_create_keys', function (Blueprint $table) {
            $table->uuid('create_key')->primary();
            $table->foreignId('retail_store_id')->constrained()->restrictOnDelete();
            $table->char('fingerprint', 64);
        });
        Schema::create('retail_store_events', function (Blueprint $table) {
            $table->foreignId('retail_store_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_type', 12);
            $table->json('previous_values')->nullable();
            $table->json('new_values');
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->primary(['retail_store_id', 'revision']);
        });
        Schema::create('retail_vendors', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
        });
        DB::table('retail_vendors')->insert([
            ['code' => 'fushion', 'name' => 'Fushion'],
            ['code' => 'mireco', 'name' => 'Mireco'],
        ]);
    }

    public function down(): void
    {
        Schema::drop('retail_vendors');
        Schema::drop('retail_store_events');
        Schema::drop('retail_store_create_keys');
        Schema::drop('retail_stores');
    }
};
