<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_profile_photos', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('mime_type', 32);
            $table->longText('encoded_contents');
            $table->char('content_hash', 64);
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::drop('portal_profile_photos');
    }
};
