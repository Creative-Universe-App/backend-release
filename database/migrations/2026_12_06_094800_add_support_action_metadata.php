<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_events', function (Blueprint $table) {
            $table->string('action_kind', 20)->nullable();
            $table->char('payload_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_events', fn (Blueprint $table) => $table->dropColumn(['action_kind', 'payload_hash']));
    }
};
