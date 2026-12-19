<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_login_tickets', function (Blueprint $table) {
            $table->id();
            $table->uuid('key')->unique();
            $table->uuid('reference')->unique();
            $table->string('summary', 200);
            $table->string('email', 254);
            $table->string('whatsapp', 16);
            $table->string('status', 24)->default('open');
            $table->foreignId('assignee_id')->nullable()->constrained('users');
            $table->timestamp('created_at');
            $table->timestamp('updated_at')->nullable();
            $table->index(['status', 'id']);
        });
        Schema::create('support_login_ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('support_login_tickets');
            $table->foreignId('actor_id')->constrained('users');
            $table->uuid('key');
            $table->char('fingerprint', 64);
            $table->string('action', 24);
            $table->string('previous_status', 24);
            $table->string('status', 24);
            $table->foreignId('previous_assignee_id')->nullable()->constrained('users');
            $table->foreignId('assignee_id')->nullable()->constrained('users');
            $table->string('channel', 12)->nullable();
            $table->text('summary')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
            $table->unique(['ticket_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::drop('support_login_ticket_events');
        Schema::drop('support_login_tickets');
    }
};
