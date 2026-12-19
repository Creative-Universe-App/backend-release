<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_photo_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orderer')->constrained('users');
            $table->foreignId('manager')->constrained('users');
            $table->foreignId('pic')->nullable()->constrained('users');
            $table->string('kind');
            $table->text('brief');
            $table->string('status')->default('preparation');
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('revision')->default(0);
            $table->string('result')->nullable();
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('fixture_photo_moodboards', function (Blueprint $table) {
            $table->foreignId('task_id')->constrained('fixture_photo_tasks');
            $table->unsignedInteger('version');
            $table->string('reference');
            $table->foreignId('author')->constrained('users');
            $table->timestamp('created_at');
            $table->string('decision')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->primary(['task_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_photo_moodboards');
        Schema::dropIfExists('fixture_photo_tasks');
    }
};
