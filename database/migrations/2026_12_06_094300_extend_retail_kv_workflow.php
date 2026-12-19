<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retail_kv_tasks', function (Blueprint $table) {
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('approved_file_id')->nullable();
        });
        Schema::create('retail_kv_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('retail_kv_tasks')->cascadeOnDelete();
            $table->foreignId('uploader_id')->constrained('users')->restrictOnDelete();
            $table->uuid('upload_key');
            $table->string('kind', 12);
            $table->unsignedInteger('version');
            $table->string('name');
            $table->string('mime_type');
            $table->longText('encoded_contents');
            $table->char('content_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['task_id', 'upload_key']);
            $table->unique(['task_id', 'kind', 'version']);
        });
    }

    public function down(): void
    {
        Schema::drop('retail_kv_files');
        Schema::table('retail_kv_tasks', function (Blueprint $table) {
            $table->dropColumn(['sent_at', 'approved_file_id']);
        });
    }
};
