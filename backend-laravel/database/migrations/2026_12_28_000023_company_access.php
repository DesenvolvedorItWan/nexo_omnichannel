<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nexo_auth_users', function (Blueprint $table) {
            $table->string('admin_company_id', 180)->nullable();
            $table->boolean('platform_operator')->default(false);
        });
        $companies = DB::table('nexo_rede_empresas')->limit(2)->pluck('id');
        if ($companies->count() === 1) {
            DB::table('nexo_auth_users')->where('dono', 1)->update(['admin_company_id' => $companies->first()]);
        }
    }

    public function down(): void
    {
        Schema::table('nexo_auth_users', fn (Blueprint $table) => $table->dropColumn(['admin_company_id', 'platform_operator']));
    }
};
