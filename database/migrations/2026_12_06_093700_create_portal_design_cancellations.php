<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->uuid('action_key');
            $table->string('source', 8);
            $table->string('status', 12);
            $table->text('reason')->nullable();
            $table->timestamp('opened_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unique(['design_request_id', 'action_key'], 'design_cancellation_action_unique');
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::drop('design_cancellations');
    }
};
