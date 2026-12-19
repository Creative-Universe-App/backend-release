<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_output_files', function (Blueprint $table): void {
            $table->unsignedBigInteger('design_request_id');
            $table->unsignedInteger('version');
            $table->string('filename', 180);
            $table->char('content_hash', 64);
            $table->longText('contents');
            $table->primary(['design_request_id', 'version']);
            $table->foreign(['design_request_id', 'version'])->references(['design_request_id', 'version'])->on('design_outputs')->cascadeOnDelete();
        });
        Schema::create('design_handoffs', function (Blueprint $table): void {
            $table->foreignId('design_request_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('mode', 12);
            $table->string('ga_reference', 180)->nullable();
            $table->timestamp('chosen_at');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedTinyInteger('stars')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->foreign(['design_request_id', 'version'])->references(['design_request_id', 'version'])->on('design_outputs')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_handoffs');
        Schema::dropIfExists('design_output_files');
    }
};
