<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_requests', fn (Blueprint $table) => $table->unsignedInteger('queue_position')->nullable());
        Schema::create('design_urgent_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('design_request_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->timestamp('created_at');
            $table->string('decision', 20)->nullable();
            $table->unsignedInteger('position')->nullable();
            $table->string('decision_reason', 1000)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->json('affected')->nullable();
        });
        Schema::create('design_reassignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->uuid('action_key');
            foreach (['actor_id', 'old_designer_id', 'new_designer_id'] as $field) {
                $table->foreignId($field)->constrained('users')->restrictOnDelete();
            }
            $table->string('reason', 16);
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['design_request_id', 'action_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_urgent_requests');
        Schema::table('design_requests', fn (Blueprint $table) => $table->dropColumn('queue_position'));
        Schema::dropIfExists('design_reassignments');
    }
};
