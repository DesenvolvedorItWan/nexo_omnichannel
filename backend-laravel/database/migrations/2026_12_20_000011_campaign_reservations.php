<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_painel_envios', function (Blueprint $t) {
            $t->string('queue_token', 36)->nullable();
            $t->bigInteger('lease_until')->nullable();
            $t->index(['status', 'lease_until', 'data'], 'nx_campaign_due');
        });
    }

    public function down(): void
    {
        // Pause publishers and drain workers first. Never schedule a possible send again.
        DB::table('nexo_painel_envios')->where('status', 'enfileirado')->update(['status' => 'revisar']);
        Schema::table('nexo_painel_envios', function (Blueprint $t) {
            $t->dropIndex('nx_campaign_due');
            $t->dropColumn(['queue_token', 'lease_until']);
        });
    }
};
