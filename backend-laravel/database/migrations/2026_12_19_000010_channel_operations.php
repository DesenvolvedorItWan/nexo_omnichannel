<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_channels', function (Blueprint $t) {
            $t->dateTime('checked_at')->nullable();
            $t->dateTime('archived_at')->nullable();
            $t->string('health_result', 40)->nullable();
            $t->string('error_code', 40)->nullable();
        });
        Schema::create('nexo_channel_audit', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('scope_id', 96)->collation('Latin1_General_100_BIN2');
            $t->string('channel_id', 220)->collation('Latin1_General_100_BIN2');
            $t->string('type', 16);
            $t->string('actor_id', 220);
            $t->string('action', 80);
            $t->dateTime('occurred_at');
            $t->index(['scope_id', 'channel_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_channel_audit');
        Schema::table('nexo_channels', fn (Blueprint $t) => $t->dropColumn(['checked_at', 'archived_at', 'health_result', 'error_code']));
    }
};
