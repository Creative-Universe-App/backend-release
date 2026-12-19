<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_form_response_access', function (Blueprint $table): void {
            $table->foreignId('form_id')->constrained('portal_form_drafts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('can_export');
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('updated_at');
            $table->primary(['form_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_form_response_access');
    }
};
