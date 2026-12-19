<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_broadcast_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('notification_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unique(['notification_id', 'user_id'], 'notification_delivery_recipient_unique');
            $table->foreign(['notification_id', 'user_id'], 'notification_delivery_recipient_fk')
                ->references(['notification_id', 'user_id'])->on('notification_recipients')->cascadeOnDelete();
            $table->index(['delivered_at', 'available_at'], 'notification_delivery_pending_ix');
        });
        DB::table('notification_broadcast_deliveries')->insertUsing(
            ['notification_id', 'user_id', 'available_at'],
            DB::table('notification_recipients')->whereNull('read_at')->select(['notification_id', 'user_id'])
                ->selectRaw('? as available_at', [now()]),
        );
    }

    public function down(): void
    {
        Schema::drop('notification_broadcast_deliveries');
    }
};
