<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_design_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('designer_id')->constrained('users')->restrictOnDelete();
            $table->string('submit_key', 64);
            $table->string('payload_hash', 64);
            $table->string('category', 64);
            $table->string('title', 120);
            $table->text('brief');
            $table->string('mode', 6);
            $table->date('requested_date')->nullable();
            $table->date('target_date');
            $table->unsignedInteger('minutes');
            $table->unsignedTinyInteger('quadrant');
            $table->unsignedTinyInteger('revision_limit')->nullable();
            $table->string('status', 16);
            $table->timestamp('submitted_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('conversation_id')->nullable()->unique()->constrained('fixture_conversations')->restrictOnDelete();
            $table->unique(['requester_id', 'submit_key']);
            $table->index(['designer_id', 'status']);
        });

        Schema::create('fixture_design_allocations', function (Blueprint $table) {
            $table->foreignId('request_id')->constrained('fixture_design_requests')->cascadeOnDelete();
            $table->date('work_date');
            $table->unsignedInteger('minutes');
            $table->primary(['request_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_design_allocations');
        Schema::dropIfExists('fixture_design_requests');
    }
};
