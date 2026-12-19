<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_requests', function (Blueprint $table) {
            $table->foreignId('moodboard_assignee_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::create('production_photo_moodboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->uuid('action_key');
            $table->unsignedInteger('version');
            $table->text('notes');
            $table->string('decision', 24)->nullable();
            $table->text('feedback')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['production_request_id', 'action_key'], 'production_photo_moodboards_request_action_unique');
            $table->unique(['production_request_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_photo_moodboards');
        Schema::table('production_requests', fn (Blueprint $table) => $table->dropConstrainedForeignId('moodboard_assignee_id'));
    }
};
