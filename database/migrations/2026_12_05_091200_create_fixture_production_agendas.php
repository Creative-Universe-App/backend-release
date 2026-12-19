<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_production_agendas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manager')->constrained('users');
            $table->foreignId('pic')->constrained('users');
            $table->date('date')->index();
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);
            $table->string('location');
            $table->string('talent')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('finished_at')->nullable();
            $table->text('note')->nullable();
        });
        foreach (['photo', 'video'] as $kind) {
            Schema::create('fixture_production_agenda_'.$kind.'s', function (Blueprint $table) use ($kind) {
                $table->foreignId('agenda_id')->constrained('fixture_production_agendas');
                $table->foreignId('task_id')->primary()->constrained('fixture_'.$kind.'_tasks');
                $table->index('agenda_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_production_agenda_videos');
        Schema::dropIfExists('fixture_production_agenda_photos');
        Schema::dropIfExists('fixture_production_agendas');
    }
};
