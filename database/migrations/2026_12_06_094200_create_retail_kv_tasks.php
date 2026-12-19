<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retail_kv_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('retail_stores')->restrictOnDelete();
            $table->foreignId('vendor_id')->constrained('retail_vendors')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('create_key');
            $table->char('fingerprint', 64);
            $table->string('title', 180)->nullable();
            $table->string('vendor_pic', 180)->nullable();
            $table->date('deadline')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamps();
            $table->unique(['created_by', 'create_key']);
        });
        Schema::create('retail_kv_people', function (Blueprint $table) {
            $table->foreignId('task_id')->constrained('retail_kv_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role', 12);
            $table->primary(['task_id', 'user_id', 'role']);
        });
        Schema::create('retail_kv_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('retail_kv_tasks')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 32);
            $table->json('details');
            $table->timestamp('created_at');
            $table->index(['task_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::drop('retail_kv_events');
        Schema::drop('retail_kv_people');
        Schema::drop('retail_kv_tasks');
    }
};
