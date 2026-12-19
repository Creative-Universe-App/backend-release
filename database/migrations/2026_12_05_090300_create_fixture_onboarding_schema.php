<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_states', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->timestamp('submitted_at');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('session_generation')->default(0);
        });
        Schema::create('creative_approval_requests', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->foreignId('reviewer_id')->nullable()->constrained('users');
            $table->string('role', 32)->nullable();
            $table->timestamp('decided_at')->nullable();
        });
        Schema::create('creative_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('role', 32);
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::drop('creative_memberships');
        Schema::drop('creative_approval_requests');
        Schema::drop('onboarding_states');
    }
};
