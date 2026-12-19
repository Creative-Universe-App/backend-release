<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_external_grants', function (Blueprint $table): void {
            $table->foreignId('designer_id')->constrained('users')->cascadeOnDelete();
            $table->string('category', 80);
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
            $table->primary(['designer_id', 'category']);
        });
        Schema::create('design_special_work', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('action_key');
            $table->string('kind', 24);
            $table->string('title', 180);
            $table->text('brief');
            $table->string('category', 80)->nullable();
            $table->timestamp('client_approved_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['created_by', 'action_key']);
        });
        Schema::create('design_special_milestones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('design_special_work')->cascadeOnDelete();
            $table->foreignId('designer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('title', 180);
            $table->date('target')->nullable();
            $table->unsignedInteger('revision')->default(1);
        });
        Schema::create('design_special_milestone_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('milestone_id')->constrained('design_special_milestones')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('designer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('title', 180);
            $table->date('target')->nullable();
            $table->unsignedInteger('revision');
            $table->string('reason', 1000);
            $table->timestamp('created_at');
            $table->unique(['milestone_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_special_milestone_history');
        Schema::dropIfExists('design_special_milestones');
        Schema::dropIfExists('design_special_work');
        Schema::dropIfExists('design_external_grants');
    }
};
