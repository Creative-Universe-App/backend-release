<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_target_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->uuid('action_key');
            $table->date('previous_target');
            $table->date('requested_date');
            $table->string('reason', 2000);
            $table->string('status', 16)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['design_request_id', 'action_key']);
            $table->index(['design_request_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_target_changes');
    }
};
