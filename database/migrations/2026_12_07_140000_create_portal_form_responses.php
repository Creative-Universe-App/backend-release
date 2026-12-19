<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_form_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('portal_form_drafts')->restrictOnDelete();
            $table->foreignId('version_id')->constrained('portal_form_versions')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('action_key');
            $table->json('answers');
            $table->timestamp('submitted_at');
            $table->timestamp('edited_at')->nullable();
            $table->unique(['form_id', 'user_id']);
            $table->unique(['form_id', 'action_key']);
        });
        Schema::create('portal_form_response_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('portal_form_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_form_response_exports');
        Schema::dropIfExists('portal_form_responses');
    }
};
