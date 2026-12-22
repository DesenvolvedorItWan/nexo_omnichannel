<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_media', function (Blueprint $t) {
            $t->string('message_id', 148)->nullable();
            $t->string('channel_binding', 64)->nullable();
            $t->integer('byte_size')->nullable();
            $t->string('origin', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nexo_media', fn (Blueprint $t) => $t->dropColumn(['message_id', 'channel_binding', 'byte_size', 'origin']));
    }
};
