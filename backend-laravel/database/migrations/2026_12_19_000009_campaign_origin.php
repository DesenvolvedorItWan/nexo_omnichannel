<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_campaign_sends', function (Blueprint $t) {
            $t->string('scope_id', 96);
            $t->string('send_id', 240)->collation('Latin1_General_100_BIN2');
            $t->primary(['scope_id', 'send_id']);
            $t->string('campaign_id', 220);
            $t->string('batch_id', 220);
            $t->string('campaign_name', 250);
            $t->string('batch_name', 250);
            $t->string('template_name', 512);
            $t->string('channel_binding', 64);
            $t->bigInteger('started_at');
            $t->bigInteger('expires_at');
            $t->index(['scope_id', 'channel_binding', 'expires_at'], 'nx_origin_recipient');
            $t->index(['scope_id', 'batch_id'], 'nx_origin_batch');
        });
        foreach (['nexo_messages', 'nexo_atendimento_protocolos'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->string('origin_send_id', 240)->collation('Latin1_General_100_BIN2')->nullable();
                $t->string('attribution', 32)->nullable();
                if ($table === 'nexo_messages') {
                    $t->bigInteger('provider_at')->nullable();
                }
                $t->index(['scope_id', 'origin_send_id'], $table.'_origin');
            });
        }
    }

    public function down(): void
    {
        foreach (['nexo_messages', 'nexo_atendimento_protocolos'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex($table.'_origin');
                $t->dropColumn($table === 'nexo_messages' ? ['origin_send_id', 'attribution', 'provider_at'] : ['origin_send_id', 'attribution']);
            });
        }
        Schema::dropIfExists('nexo_campaign_sends');
    }
};
