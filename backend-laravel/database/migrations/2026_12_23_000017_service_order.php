<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_service_order_backup', function (Blueprint $t) {
            $t->string('scope_id', 150);
            $t->string('service_id', 150);
            $t->bigInteger('previous')->nullable();
            $t->bigInteger('assigned');
        });
        foreach (DB::table('nexo_wa_setores')->distinct()->pluck('scope_id') as $scope) {
            $q = DB::table('nexo_wa_setores')->where('scope_id', $scope);
            $next = max(0, (int) (clone $q)->max('ordem'));
            $seen = [];
            foreach ($q->orderBy('criado_em')->orderBy('id')->get() as $s) {
                if ($s->ordem > 0 && ! isset($seen[$s->ordem])) {
                    $seen[$s->ordem] = true;

                    continue;
                }
                DB::table('nexo_service_order_backup')->insert(['scope_id' => $scope, 'service_id' => $s->id, 'previous' => $s->ordem, 'assigned' => ++$next]);
                DB::table('nexo_wa_setores')->where(['scope_id' => $scope, 'id' => $s->id])->update(['ordem' => $next]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('nexo_service_order_backup')->get() as $r) {
            DB::table('nexo_wa_setores')->where(['scope_id' => $r->scope_id, 'id' => $r->service_id, 'ordem' => $r->assigned])->update(['ordem' => $r->previous]);
        }
        Schema::drop('nexo_service_order_backup');
    }
};
