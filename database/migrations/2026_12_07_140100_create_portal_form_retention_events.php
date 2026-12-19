<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_form_retention_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('portal_form_drafts')->restrictOnDelete();
            $table->unsignedBigInteger('response_id')->unique();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_form_retention_events');
    }
};
