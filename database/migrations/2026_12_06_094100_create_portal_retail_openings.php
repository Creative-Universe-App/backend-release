<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retail_store_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retail_store_id')->constrained()->restrictOnDelete();
            $table->uuid('create_key');
            $table->unsignedInteger('revision')->default(1);
            $table->string('status', 12);
            $table->date('scheduled')->nullable();
            $table->date('actual')->nullable();
            $table->timestamps();
            $table->unique(['retail_store_id', 'create_key'], 'retail_opening_create_unique');
            $table->index(['scheduled', 'status']);
        });
        Schema::create('retail_opening_stages', function (Blueprint $table) {
            $table->foreignId('opening_id')->constrained('retail_store_openings')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('status', 16);
            $table->boolean('required');
            $table->date('due')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('pic_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->primary(['opening_id', 'code']);
        });
        Schema::create('retail_opening_events', function (Blueprint $table) {
            $table->foreignId('opening_id')->constrained('retail_store_openings')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('previous_values')->nullable();
            $table->json('new_values');
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->primary(['opening_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::drop('retail_opening_events');
        Schema::drop('retail_opening_stages');
        Schema::drop('retail_store_openings');
    }
};
