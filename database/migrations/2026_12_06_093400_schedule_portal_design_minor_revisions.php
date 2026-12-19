<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_revision_work', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('design_request_id');
            $table->unsignedInteger('version');
            $table->foreign(['design_request_id', 'version'])->references(['design_request_id', 'version'])->on('design_orderer_reviews')->cascadeOnDelete();
            $table->unique(['design_request_id', 'version']);
            $table->foreignId('estimated_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('estimated_minutes');
            $table->boolean('can_split');
            $table->timestamp('ready_at');
            $table->date('planned_start_date');
            $table->date('estimated_date');
            $table->unsignedInteger('resolved_output_version')->nullable();
        });
        Schema::create('design_revision_allocations', function (Blueprint $table) {
            $table->foreignId('revision_id')->constrained('design_revision_work')->cascadeOnDelete();
            $table->date('work_date');
            $table->unsignedInteger('minutes');
            $table->primary(['revision_id', 'work_date']);
        });
        Schema::table('design_work_sessions', function (Blueprint $table) {
            $table->foreignId('revision_id')->nullable()->constrained('design_revision_work')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('design_work_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revision_id');
        });
        Schema::drop('design_revision_allocations');
        Schema::drop('design_revision_work');
    }
};
