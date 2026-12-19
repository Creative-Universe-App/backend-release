<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_request_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->uuid('create_key');
            $table->char('initial_fingerprint', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->string('stage', 16)->default('brief');
            $table->string('title')->nullable();
            $table->longText('brief')->nullable();
            $table->string('work_type_code', 80)->nullable();
            $table->string('category_code', 80)->nullable();
            $table->unsignedBigInteger('designer_id')->nullable();
            $table->string('mode', 16)->nullable();
            $table->date('requested_date')->nullable();
            $table->json('reference_links')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'create_key']);
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::drop('design_request_drafts');
    }
};
