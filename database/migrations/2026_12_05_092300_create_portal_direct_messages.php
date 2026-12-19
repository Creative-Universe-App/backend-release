<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->foreignId('direct_lower_id')->nullable()->constrained('users');
            $table->foreignId('direct_higher_id')->nullable()->constrained('users');
            $table->timestamp('created_at');
            $table->timestamp('last_activity_at');
            $table->unique(['direct_lower_id', 'direct_higher_id']);
        });
        Schema::create('conversation_members', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('muted_at')->nullable();
            $table->primary(['conversation_id', 'user_id']);
            $table->index(['user_id', 'archived_at']);
        });
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('sender_id');
            $table->uuid('client_send_id');
            $table->text('body');
            $table->timestamp('created_at');
            $table->foreign(['conversation_id', 'sender_id'])->references(['conversation_id', 'user_id'])->on('conversation_members');
            $table->unique(['conversation_id', 'sender_id', 'client_send_id']);
            $table->index(['conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::drop('messages');
        Schema::drop('conversation_members');
        Schema::drop('conversations');
    }
};
