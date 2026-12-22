<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_media_outbox', function (Blueprint $t) {
            $t->char('event_key', 64);
            $t->integer('part');
            $t->longText('payload');
            $t->bigInteger('available')->index();
            $t->primary(['event_key', 'part']);
        });
    }

    public function down(): void
    {
        if (DB::table('nexo_media_outbox')->exists()) {
            throw new RuntimeException('Drene a fila de anexos antes da reversão.');
        }
        Schema::dropIfExists('nexo_media_outbox');
    }
};
