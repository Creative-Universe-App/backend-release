<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_outputs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->uuid('action_key');
            $table->unsignedInteger('version');
            $table->text('reference');
            $table->text('working_reference')->nullable();
            $table->string('decision', 20)->nullable();
            $table->text('feedback')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('orderer_feedback')->nullable();
            $table->timestamp('revision_requested_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['production_request_id', 'action_key']);
            $table->unique(['production_request_id', 'version']);
        });
        Schema::create('production_publication_records', function (Blueprint $table): void {
            $table->foreignId('output_id')->primary()->constrained('production_outputs')->cascadeOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->text('reference');
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_publication_records');
        Schema::dropIfExists('production_outputs');
    }
};
