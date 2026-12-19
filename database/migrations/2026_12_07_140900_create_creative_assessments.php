<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creative_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('period', 7);
            $table->unsignedInteger('revision')->default(0);
            $table->json('rubric');
            $table->json('scores');
            $table->json('attendance')->nullable();
            $table->json('correction')->nullable();
            $table->unique(['user_id', 'period']);
        });
        Schema::create('creative_assessment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_id')->constrained('creative_assessments')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->json('changes');
            $table->timestamp('created_at');
            $table->unique(['assessment_id', 'revision']);
        });
        Schema::create('creative_assessment_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_id')->constrained('creative_assessments')->restrictOnDelete();
            $table->foreignId('publisher_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('source_revision');
            $table->json('snapshot');
            $table->timestamp('published_at');
            $table->unique(['assessment_id', 'version']);
            $table->unique(['assessment_id', 'source_revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_assessment_reports');
        Schema::dropIfExists('creative_assessment_events');
        Schema::dropIfExists('creative_assessments');
    }
};
