<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_form_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->uuid('create_key');
            $table->char('initial_fingerprint', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->json('definition');
            $table->timestamps();
            $table->unique(['owner_id', 'create_key']);
            $table->index(['owner_id', 'updated_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::drop('portal_form_drafts');
    }
};
