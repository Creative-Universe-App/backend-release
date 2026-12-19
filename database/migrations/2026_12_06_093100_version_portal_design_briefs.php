<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_requests', function (Blueprint $table) {
            $table->unsignedInteger('brief_version')->default(1);
        });
        Schema::create('design_request_briefs', function (Blueprint $table) {
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->longText('brief');
            $table->json('reference_links')->nullable();
            $table->timestamp('created_at');
            $table->primary(['design_request_id', 'version']);
        });
        Schema::create('design_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('design_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('brief_version');
            $table->string('kind', 24);
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
            $table->unique(['design_request_id', 'brief_version', 'kind'], 'design_request_version_event_unique');
        });
        DB::table('design_request_briefs')->insertUsing(
            ['design_request_id', 'version', 'author_id', 'title', 'brief', 'reference_links', 'created_at'],
            DB::table('design_requests as requests')->join('design_request_drafts as drafts', 'drafts.id', '=', 'requests.draft_id')
                ->selectRaw('requests.id, 1, drafts.user_id, drafts.title, drafts.brief, drafts.reference_links, requests.submitted_at'),
        );
    }

    public function down(): void
    {
        Schema::drop('design_request_events');
        Schema::drop('design_request_briefs');
        Schema::table('design_requests', function (Blueprint $table) {
            $table->dropColumn('brief_version');
        });
    }
};
