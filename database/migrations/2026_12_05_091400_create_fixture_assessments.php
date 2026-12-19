<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_assessment_grants', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('scope', 12);
            $table->primary(['user_id', 'scope']);
        });
        Schema::create('fixture_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('period', 7);
            $table->unsignedInteger('revision')->default(0);
            $defaultScores = DB::connection()->getDriverName() === 'mysql' ? DB::raw('(JSON_OBJECT())') : '{}';
            $table->json('scores')->default($defaultScores);
            $table->json('correction')->nullable();
            $table->unique(['user_id', 'period']);
        });
        Schema::create('fixture_assessment_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('fixture_assessments')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('publisher_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->json('snapshot');
            $table->unique(['assessment_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_assessment_reports');
        Schema::dropIfExists('fixture_assessments');
        Schema::dropIfExists('fixture_assessment_grants');
    }
};
