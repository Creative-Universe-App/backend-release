<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('permission', 60);
            $table->foreignId('granted_by_user_id')->constrained('users');
            $table->timestamp('granted_at');
            $table->timestamp('ended_at')->nullable();
            $table->index(['user_id', 'permission', 'ended_at']);
        });
        Schema::create('portal_account_restrictions', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained();
            $table->string('status', 16);
            $table->text('reason')->nullable();
            $table->timestamp('resumes_at')->nullable();
        });
        Schema::create('account_access_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->string('previous_status', 16);
            $table->string('new_status', 16);
            $table->text('reason')->nullable();
            $table->timestamp('effective_at');
            $table->timestamp('created_at');
            $table->index(['user_id', 'id']);
        });
        Schema::create('account_admin_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('action', 32);
            $table->json('changes');
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::drop('account_admin_events');
        Schema::drop('account_access_events');
        Schema::drop('portal_account_restrictions');
        Schema::drop('user_permissions');
    }
};
