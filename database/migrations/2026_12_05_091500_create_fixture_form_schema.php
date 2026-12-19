<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->text('draft');
            $table->unsignedInteger('current_version')->default(0);
            $table->boolean('open')->default(false);
        });
        Schema::create('fixture_form_versions', function (Blueprint $table) {
            $table->foreignId('form_id')->constrained('fixture_forms');
            $table->unsignedInteger('version');
            $table->text('definition');
            $table->primary(['form_id', 'version']);
        });
        Schema::create('fixture_form_responses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('form_id');
            $table->unsignedInteger('version');
            $table->foreignId('account_id')->constrained('users');
            $table->text('answers');
            $table->foreign(['form_id', 'version'])->references(['form_id', 'version'])->on('fixture_form_versions');
            $table->unique(['form_id', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_form_responses');
        Schema::dropIfExists('fixture_form_versions');
        Schema::dropIfExists('fixture_forms');
    }
};
