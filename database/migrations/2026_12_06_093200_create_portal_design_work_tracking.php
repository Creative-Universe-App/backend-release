<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_requests', function (Blueprint $table) {
            $table->timestamp('first_started_at')->nullable();
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('first_delivered_at')->nullable();
            $table->unsignedInteger('first_delivered_version')->nullable();
        });
        Schema::create('design_work_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('designer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('active_designer_id')->nullable()->unique()->constrained('users')->restrictOnDelete();
            $table->string('kind', 16);
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 24)->nullable();
            $table->foreignId('trigger_design_id')->nullable()->constrained('design_requests')->restrictOnDelete();
            $table->index(['design_request_id', 'started_at']);
        });
        Schema::create('design_outputs', function (Blueprint $table) {
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submit_key');
            $table->text('output');
            $table->timestamp('submitted_at');
            $table->primary(['design_request_id', 'version']);
            $table->unique(['design_request_id', 'submit_key']);
        });
        Schema::create('design_output_reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('design_request_id');
            $table->unsignedInteger('version');
            $table->foreign(['design_request_id', 'version'])->references(['design_request_id', 'version'])->on('design_outputs')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 12);
            $table->text('reason')->nullable();
            $table->timestamp('reviewed_at');
            $table->primary(['design_request_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::drop('design_output_reviews');
        Schema::drop('design_outputs');
        Schema::drop('design_work_sessions');
        Schema::table('design_requests', function (Blueprint $table) {
            $table->dropColumn(['first_started_at', 'sla_due_at', 'first_delivered_at', 'first_delivered_version']);
        });
    }
};
