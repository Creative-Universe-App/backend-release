<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_conversations', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('fixture_conversation_members', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained('fixture_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['conversation_id', 'user_id']);
        });

        Schema::create('fixture_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('fixture_conversations')->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->string('send_key', 64);
            $table->text('body');
            $table->unsignedBigInteger('reply_to')->nullable();
            $table->text('encoded_attachment')->nullable();
            $table->timestamp('created_at');
            $table->unique(['conversation_id', 'sender_id', 'send_key']);
            $table->unique(['conversation_id', 'id']);
            $table->foreign(['conversation_id', 'reply_to'])->references(['conversation_id', 'id'])->on('fixture_messages');
        });

        Schema::create('fixture_message_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('fixture_messages')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->unique(['recipient_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_message_notifications');
        Schema::dropIfExists('fixture_messages');
        Schema::dropIfExists('fixture_conversation_members');
        Schema::dropIfExists('fixture_conversations');
    }
};
