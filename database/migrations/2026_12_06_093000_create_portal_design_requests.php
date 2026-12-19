<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')->unique()->constrained('design_request_drafts')->restrictOnDelete();
            $table->foreignId('designer_id')->constrained('users')->restrictOnDelete();
            $table->string('category_code', 80);
            $table->string('status', 16);
            $table->date('requested_date')->nullable();
            $table->date('target_date');
            $table->unsignedInteger('accepted_minutes')->nullable();
            $table->unsignedTinyInteger('accepted_quadrant')->nullable();
            $table->unsignedTinyInteger('revision_limit')->nullable();
            $table->foreignId('conversation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamp('submitted_at');
            $table->timestamp('accepted_at')->nullable();
            $table->index(['designer_id', 'status', 'id']);
        });
        Schema::create('design_request_allocations', function (Blueprint $table) {
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->unsignedInteger('minutes');
            $table->primary(['design_request_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::drop('design_request_allocations');
        Schema::drop('design_requests');
    }
};
