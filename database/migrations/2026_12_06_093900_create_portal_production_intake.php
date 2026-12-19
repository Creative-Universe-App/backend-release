<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orderer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('create_key');
            $table->char('initial_fingerprint', 64);
            $table->string('kind', 8);
            $table->string('status', 16);
            $table->unsignedInteger('brief_version')->default(1);
            $table->unsignedInteger('approved_brief_version')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('brief_approved_at')->nullable();
            $table->unique(['created_by', 'create_key'], 'production_request_create_unique');
            $table->index(['orderer_id', 'status', 'id']);
        });
        Schema::create('production_request_briefs', function (Blueprint $table) {
            $table->foreignId('production_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->json('details');
            $table->timestamp('created_at');
            $table->primary(['production_request_id', 'version']);
        });
        Schema::create('production_brief_approvals', function (Blueprint $table) {
            $table->unsignedBigInteger('production_request_id');
            $table->unsignedInteger('version');
            $table->foreign(['production_request_id', 'version'], 'production_approval_brief_fk')
                ->references(['production_request_id', 'version'])->on('production_request_briefs')->cascadeOnDelete();
            $table->string('side', 8);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
            $table->primary(['production_request_id', 'version', 'side']);
            $table->unique(['production_request_id', 'version', 'actor_id'], 'production_approval_actor_unique');
        });
    }

    public function down(): void
    {
        Schema::drop('production_brief_approvals');
        Schema::drop('production_request_briefs');
        Schema::drop('production_requests');
    }
};
