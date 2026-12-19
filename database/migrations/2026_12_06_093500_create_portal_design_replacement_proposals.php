<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_replacement_proposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_design_id');
            $table->unsignedInteger('version');
            $table->foreign(['original_design_id', 'version'], 'design_proposal_orderer_review_fk')
                ->references(['design_request_id', 'version'])->on('design_orderer_reviews')->cascadeOnDelete();
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $table->uuid('submit_key');
            $table->char('payload_hash', 64);
            $table->json('proposed_brief');
            $table->text('reason');
            $table->string('status', 12);
            $table->timestamp('proposed_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('replacement_design_id')->nullable()->constrained('design_requests')->restrictOnDelete();
            $table->unique('replacement_design_id', 'design_proposal_replacement_unique');
            $table->unique(['original_design_id', 'submit_key'], 'design_proposal_submit_key_unique');
            $table->index(['status', 'id'], 'design_proposal_status_index');
        });
    }

    public function down(): void
    {
        Schema::drop('design_replacement_proposals');
    }
};
