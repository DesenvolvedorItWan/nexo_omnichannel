<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_messages', fn (Blueprint $t) => $t->index(['scope_id', 'protocolo_id', 'created_at']));
        Schema::create('nexo_reply_outbox', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->string('scope_id', 220);
            $t->string('message_id', 120);
            $t->bigInteger('available');
            $t->bigInteger('expires');
            $t->unique(['scope_id', 'message_id']);
            $t->index(['available', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_reply_outbox');
        Schema::table('nexo_messages', fn (Blueprint $t) => $t->dropIndex(['scope_id', 'protocolo_id', 'created_at']));
    }
};
