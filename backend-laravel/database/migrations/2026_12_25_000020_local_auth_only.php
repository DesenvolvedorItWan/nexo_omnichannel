<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('itwan_identities')) {
            return;
        }
        if (DB::table('itwan_identities')->lockForUpdate()->exists()) {
            throw new RuntimeException('Há vínculos externos. Confirme o acesso local, exporte e remova os vínculos antes de repetir a migração.');
        }
        Schema::drop('itwan_identities');
    }

    public function down(): void
    {
        Schema::create('itwan_identities', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant');
            $table->uuid('object_id');
            $table->string('user_key', 96);
            $table->boolean('enabled')->default(true);
            $table->unique(['tenant', 'object_id']);
            $table->unique(['tenant', 'user_key']);
        });
    }
};
