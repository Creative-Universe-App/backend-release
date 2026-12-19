<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_orderer_reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('design_request_id');
            $table->unsignedInteger('version');
            $table->foreign(['design_request_id', 'version'])->references(['design_request_id', 'version'])->on('design_outputs')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 12);
            $table->string('revision_kind', 8)->nullable();
            $table->text('reason')->nullable();
            $table->string('outcome', 16);
            $table->timestamp('reviewed_at');
            $table->primary(['design_request_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_orderer_reviews');
    }
};
