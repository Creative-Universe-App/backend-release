<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_retail_stores', function (Blueprint $t) {
            $t->id();
            $t->string('identity')->unique();
            $t->string('name');
            $t->string('location');
        });
        Schema::create('fixture_retail_openings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained('fixture_retail_stores');
            $t->date('scheduled')->nullable()->index();
            $t->date('actual')->nullable();
            $t->string('status')->default('planned');
            $t->unsignedInteger('revision')->default(1);
        });
        Schema::create('fixture_retail_stages', function (Blueprint $t) {
            $t->foreignId('opening_id')->constrained('fixture_retail_openings')->cascadeOnDelete();
            $t->string('code');
            $t->string('status');
            $t->boolean('required');
            $t->date('due')->nullable();
            $t->text('note')->nullable();
            $t->primary(['opening_id', 'code']);
        });
        Schema::create('fixture_retail_branding_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained('fixture_retail_stores');
            $t->foreignId('opening_id')->nullable()->constrained('fixture_retail_openings');
            $t->foreignId('actor')->constrained('users');
            $t->json('details');
            $t->dateTime('recorded_at');
        });
        Schema::create('fixture_retail_access', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained('users');
            $t->string('scope');
            $t->primary(['user_id', 'scope']);
        });
        Schema::create('fixture_retail_vendors', function (Blueprint $t) {
            $t->string('code')->primary();
            $t->string('name');
        });
        DB::table('fixture_retail_vendors')->insert([
            ['code' => 'fushion', 'name' => 'Fushion'], ['code' => 'mireco', 'name' => 'Mireco'],
        ]);
        Schema::create('fixture_retail_tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained('fixture_retail_stores');
            $t->foreignId('creator')->constrained('users');
            $t->string('reference');
            $t->string('fingerprint');
            $t->unique(['creator', 'reference']);
            $t->string('vendor');
            $t->foreign('vendor')->references('code')->on('fixture_retail_vendors');
            $t->string('vendor_pic')->nullable();
            $t->string('title')->nullable();
            $t->date('deadline')->nullable();
            $t->string('status')->default('pending');
            $t->dateTime('sent_at')->nullable();
            $t->dateTime('created_at')->index();
        });
        foreach (['assignees', 'cc'] as $kind) {
            Schema::create('fixture_retail_'.$kind, function (Blueprint $t) {
                $t->foreignId('task_id')->constrained('fixture_retail_tasks')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users');
                $t->primary(['task_id', 'user_id']);
            });
        }
        Schema::create('fixture_retail_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained('fixture_retail_tasks')->cascadeOnDelete();
            $t->foreignId('uploader')->constrained('users');
            $t->string('kind');
            $t->unsignedInteger('version');
            $t->text('content');
            $t->dateTime('created_at');
            $t->unique(['task_id', 'kind', 'version']);
        });
        Schema::create('fixture_retail_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained('fixture_retail_tasks')->cascadeOnDelete();
            $t->foreignId('actor')->constrained('users');
            $t->string('type');
            $t->json('details');
            $t->dateTime('recorded_at');
        });
    }

    public function down(): void
    {
        foreach (['events', 'files', 'cc', 'assignees', 'tasks', 'vendors', 'access', 'branding_events', 'stages', 'openings', 'stores'] as $table) {
            Schema::dropIfExists('fixture_retail_'.$table);
        }
    }
};
