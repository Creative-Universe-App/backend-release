<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_form_drafts', function (Blueprint $table) {
            $table->string('publication_status')->default('draft');
        });
        Schema::create('portal_form_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('portal_form_drafts')->restrictOnDelete();
            $table->unsignedInteger('version_no');
            $table->unsignedInteger('draft_revision');
            $table->json('definition');
            $table->foreignId('published_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->unique(['form_id', 'version_no']);
            $table->unique(['form_id', 'draft_revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_form_versions');
        Schema::table('portal_form_drafts', fn (Blueprint $table) => $table->dropColumn('publication_status'));
    }
};
