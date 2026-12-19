<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_agendas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pic')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->date('date');
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);
            $table->string('location', 120);
            $table->string('talent', 120)->nullable();
            $table->string('status', 12)->default('scheduled');
            $table->unsignedInteger('revision')->default(1);
            $table->index(['date', 'status']);
        });
        Schema::create('production_agenda_tasks', function (Blueprint $table): void {
            $table->foreignId('agenda_id')->constrained('production_agendas')->cascadeOnDelete();
            $table->foreignId('task_id')->constrained('production_requests')->restrictOnDelete();
            $table->primary(['agenda_id', 'task_id']);
            $table->index('task_id');
        });
        Schema::create('production_agenda_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agenda_id')->constrained('production_agendas')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('action', 16);
            $table->string('reason', 1000);
            $table->json('previous');
            $table->timestamp('created_at');
            $table->unique(['agenda_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_agenda_events');
        Schema::dropIfExists('production_agenda_tasks');
        Schema::dropIfExists('production_agendas');
    }
};
