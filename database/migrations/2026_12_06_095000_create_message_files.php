<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_files', function (Blueprint $table) {
            $table->foreignId('message_id')->primary()->constrained('messages');
            $table->string('filename');
            $table->char('content_hash', 64);
            $table->longText('encoded_contents');
        });
    }

    public function down(): void
    {
        Schema::drop('message_files');
    }
};
