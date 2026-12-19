<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_user_id')->constrained('users');
            $table->foreignId('assignee_user_id')->nullable()->constrained('users');
            $table->foreignId('conversation_id')->nullable()->unique()->constrained('fixture_conversations');
            $table->uuid('key');
            $table->string('module', 60);
            $table->string('summary', 200);
            $table->text('description');
            $table->text('steps')->nullable();
            $table->string('status')->default('open');
            $table->timestamps();
            $table->unique(['reporter_user_id', 'key']);
            $table->index(['status', 'id']);
        });
        Schema::create('fixture_support_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('fixture_support_tickets');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('status');
            $table->text('note')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_support_events');
        Schema::dropIfExists('fixture_support_tickets');
    }
};
