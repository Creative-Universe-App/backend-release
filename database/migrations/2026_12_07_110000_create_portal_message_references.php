<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_references', function (Blueprint $table): void {
            $table->foreignId('message_id')->primary()->constrained('messages')->cascadeOnDelete();
            $table->string('target_type', 32);
            $table->unsignedBigInteger('target_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_references');
    }
};
