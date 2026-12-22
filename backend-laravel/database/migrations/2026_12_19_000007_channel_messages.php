<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['nexo_atendimento_protocolos', 'nexo_messages'] as $name) {
            Schema::table($name, function (Blueprint $t) use ($name) {
                $t->string('channel_id', 220)->collation('Latin1_General_100_BIN2')->nullable();
                $t->string('channel_type', 16)->nullable();
                $t->string('channel_binding', 64)->nullable();
                if ($name === 'nexo_messages') {
                    $t->string('external_message_id', 320)->collation('Latin1_General_100_BIN2')->nullable();
                    $t->string('delivery_status', 16)->nullable();
                    $t->index(['scope_id', 'external_message_id'], 'nx_msg_external');
                }
            });
        }
        Schema::create('nexo_send_attempts', function (Blueprint $t) {
            $t->string('scope_id', 96);
            $t->string('kind', 16);
            $t->string('local_id', 240)->collation('Latin1_General_100_BIN2');
            $t->primary(['scope_id', 'kind', 'local_id']);
            $t->string('channel_id', 220)->collation('Latin1_General_100_BIN2')->nullable();
            $t->string('channel_type', 16)->nullable();
            $t->string('external_message_id', 320)->collation('Latin1_General_100_BIN2')->nullable();
            $t->string('status', 16);
            $t->string('reason')->nullable();
            $t->timestamps();
            $t->index(['scope_id', 'external_message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_send_attempts');
        Schema::table('nexo_messages', function (Blueprint $t) {
            $t->dropIndex('nx_msg_external');
            $t->dropColumn(['external_message_id', 'delivery_status']);
        });
        foreach (['nexo_messages', 'nexo_atendimento_protocolos'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->dropColumn(['channel_id', 'channel_type', 'channel_binding']));
        }
    }
};
