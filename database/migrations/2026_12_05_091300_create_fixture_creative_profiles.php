<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_creative_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('job_title')->nullable();
            $table->json('specializations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_creative_profiles');
    }
};
