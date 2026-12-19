<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_preferences', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('language_code', 20);
            $table->string('theme', 20);
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::drop('user_preferences');
    }
};
