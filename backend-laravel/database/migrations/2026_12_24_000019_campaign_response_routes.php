<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_marketing_batches', function (Blueprint $t) {
            $t->string('response_flow_id', 220)->nullable();
            $t->string('fallback_service_id', 220)->nullable();
        });
        Schema::table('nexo_flow_sessions', fn (Blueprint $t) => $t->string('fallback_service_id', 220)->nullable());
    }

    public function down(): void
    {
        Schema::table('nexo_flow_sessions', fn (Blueprint $t) => $t->dropColumn('fallback_service_id'));
        Schema::table('nexo_marketing_batches', fn (Blueprint $t) => $t->dropColumn(['response_flow_id', 'fallback_service_id']));
    }
};
