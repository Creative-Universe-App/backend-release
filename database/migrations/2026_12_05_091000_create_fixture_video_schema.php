<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_video_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orderer')->constrained('users');
            $table->foreignId('manager')->constrained('users');
            foreach (['scriptwriter', 'shooter', 'editor', 'uploader'] as $pic) {
                $table->foreignId($pic)->nullable()->constrained('users');
            }
            $table->string('status')->default('brief');
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedInteger('brief_version')->default(1);
            $table->unsignedInteger('output_version')->default(0);
            $table->unsignedInteger('final_version')->nullable();
            $table->unsignedInteger('priority')->nullable();
            $table->boolean('is_public');
            $table->string('publication');
            $table->string('account')->nullable();
            $table->string('quota_period', 7)->nullable();
            $table->text('script')->nullable();
            foreach (['shoot_on', 'edit_on', 'finalize_on'] as $date) {
                $table->date($date)->nullable();
            }
        });
        foreach (['briefs', 'outputs'] as $kind) {
            Schema::create('fixture_video_'.$kind, function (Blueprint $table) {
                $table->foreignId('task_id')->constrained('fixture_video_tasks')->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->text('content');
                $table->primary(['task_id', 'version']);
            });
        }
        Schema::create('fixture_video_brief_approvals', function (Blueprint $table) {
            $table->foreignId('task_id');
            $table->unsignedInteger('version');
            $table->string('side');
            $table->foreignId('actor')->constrained('users');
            $table->timestamp('recorded_at');
            $table->foreign(['task_id', 'version'])->references(['task_id', 'version'])->on('fixture_video_briefs')->cascadeOnDelete();
            $table->primary(['task_id', 'version', 'side']);
        });
        Schema::create('fixture_video_quota', function (Blueprint $table) {
            $table->string('account');
            $table->string('period', 7);
            $table->unsignedInteger('allocated')->default(0);
            $table->unsignedInteger('used')->default(0);
            $table->primary(['account', 'period']);
        });
        Schema::create('fixture_video_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('fixture_video_tasks')->cascadeOnDelete();
            $table->foreignId('actor')->constrained('users');
            $table->string('action');
            $table->json('details');
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        foreach (['events', 'quota', 'brief_approvals', 'outputs', 'briefs', 'tasks'] as $suffix) {
            Schema::dropIfExists('fixture_video_'.$suffix);
        }
    }
};
