<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_support_login_tickets', function (Blueprint $table) {
            $table->id();
            $table->uuid('key')->unique();
            $table->uuid('reference')->unique();
            $table->string('summary', 200);
            $table->string('email', 254);
            $table->string('whatsapp', 16);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_support_login_tickets');
    }
};
