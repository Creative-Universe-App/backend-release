<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_special_work', function (Blueprint $table): void {
            $table->boolean('requires_ceo_acc')->default(false);
            $table->text('handoff_reference')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
        });
        Schema::table('design_special_milestones', function (Blueprint $table): void {
            $table->string('status', 16)->default('planned');
            $table->unsignedInteger('estimated_minutes')->nullable();
        });
        Schema::create('design_milestone_allocations', function (Blueprint $table): void {
            $table->foreignId('milestone_id')->constrained('design_special_milestones')->cascadeOnDelete();
            $table->foreignId('designer_id')->constrained('users')->restrictOnDelete();
            $table->date('work_date');
            $table->unsignedInteger('minutes');
            $table->timestamp('released_at')->nullable();
            $table->unsignedInteger('revision');
            $table->primary(['milestone_id', 'revision', 'work_date']);
            $table->index(['designer_id', 'work_date']);
        });
        Schema::create('design_project_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('design_special_work')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 16);
            $table->string('reference', 1000);
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_project_decisions');
        Schema::dropIfExists('design_milestone_allocations');
        Schema::table('design_special_milestones', fn (Blueprint $table) => $table->dropColumn(['status', 'estimated_minutes']));
        Schema::table('design_special_work', fn (Blueprint $table) => $table->dropColumn(['requires_ceo_acc', 'handoff_reference', 'closed_by', 'closed_at']));
    }
};
