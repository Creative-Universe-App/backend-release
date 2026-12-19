<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_work_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_session_id')->constrained('design_work_sessions')->cascadeOnDelete();
            $table->uuid('action_key');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->string('source', 8);
            $table->string('status', 12);
            $table->text('reason')->nullable();
            $table->timestamp('opened_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('resume_session_id')->nullable()->unique()->constrained('design_work_sessions')->nullOnDelete();
            $table->unique(['work_session_id', 'action_key'], 'design_work_pause_action_unique');
            $table->index(['work_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::drop('design_work_pauses');
    }
};
