<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_preproduction_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('brief_version');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->json('material');
            $table->timestamp('created_at');
            $table->index(['production_request_id', 'id']);
        });
        Schema::create('video_assignment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_request_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 32);
            $table->foreignId('previous_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('brief_version');
            $table->string('reason', 1000);
            $table->timestamp('created_at');
            $table->index(['production_request_id', 'stage', 'id']);
        });
        Schema::create('video_priority_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('brief_version');
            $table->unsignedInteger('priority');
            $table->string('reason', 1000);
            $table->timestamp('created_at');
            $table->index(['production_request_id', 'brief_version', 'id'], 'video_priority_events_request_brief_id_index');
        });
    }

    public function down(): void
    {
        Schema::drop('video_priority_events');
        Schema::drop('video_assignment_events');
        Schema::drop('video_preproduction_versions');
    }
};
