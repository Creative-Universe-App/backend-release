<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixture_design_requests', function (Blueprint $table) {
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('first_delivered_at')->nullable();
            $table->unsignedBigInteger('first_version_id')->nullable();
            $table->unsignedInteger('minor_used')->default(0);
            $table->unsignedTinyInteger('rating')->nullable();
            $table->unsignedBigInteger('replacement_id')->nullable()->unique();
        });
        Schema::create('fixture_design_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('fixture_design_requests')->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->text('output');
            $table->timestamp('submitted_at');
            $table->unique(['request_id', 'number']);
        });
        Schema::create('fixture_design_reviews', function (Blueprint $table) {
            $table->foreignId('version_id')->constrained('fixture_design_versions')->restrictOnDelete();
            $table->string('stage', 8);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 16);
            $table->text('reason')->nullable();
            $table->timestamp('decided_at');
            $table->primary(['version_id', 'stage']);
        });
        Schema::create('fixture_design_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('fixture_design_requests')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 32);
            $table->text('details');
            $table->timestamp('occurred_at');
            $table->index(['request_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_design_events');
        Schema::dropIfExists('fixture_design_reviews');
        Schema::dropIfExists('fixture_design_versions');
        Schema::table('fixture_design_requests', function (Blueprint $table) {
            $table->dropUnique(['replacement_id']);
            $table->dropColumn(['sla_due_at', 'first_delivered_at', 'first_version_id', 'minor_used', 'rating', 'replacement_id']);
        });
    }
};
