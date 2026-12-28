<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_auth_users', function (Blueprint $table) {
            $table->bigInteger('session_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('nexo_auth_users', function (Blueprint $table) {
            $table->dropColumn('session_version');
        });
    }
};
