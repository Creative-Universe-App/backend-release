<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_events', function (Blueprint $table) {
            $table->uuid('action_key')->nullable();
            $table->text('public_note')->nullable();
            $table->unique(['ticket_id', 'action_key']);
        });
    }

    public function down(): void
    {
        Schema::table('support_events', function (Blueprint $table) {
            $table->dropUnique(['ticket_id', 'action_key']);
            $table->dropColumn(['action_key', 'public_note']);
        });
    }
};
