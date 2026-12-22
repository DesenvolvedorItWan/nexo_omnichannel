<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['contacts' => 'created_at', 'atendimento_protocolos' => 'aberto_em'];

    public function up(): void
    {
        DB::transaction(function () {
            Schema::create('nexo_code_counters', function (Blueprint $t) {
                $t->string('scope_id', 96);
                $t->string('kind', 32);
                $t->bigInteger('last_code');
                $t->primary(['scope_id', 'kind']);
            });
            $grammar = DB::connection()->getQueryGrammar();
            $counters = $grammar->wrapTable('nexo_code_counters');
            foreach (self::TABLES as $kind => $date) {
                $name = 'nexo_'.$kind;
                $table = $grammar->wrapTable($name);
                DB::statement("ALTER TABLE $table ADD [code] BIGINT NULL");
                DB::statement("WITH numbered AS (
                    SELECT [code], ROW_NUMBER() OVER (PARTITION BY [scope_id] ORDER BY
                        CASE WHEN TRY_CONVERT(datetimeoffset(7),[$date],127) IS NULL THEN 1 ELSE 0 END,
                        TRY_CONVERT(datetimeoffset(7),[$date],127), [id] COLLATE Latin1_General_100_BIN2) AS rn
                    FROM $table WITH (TABLOCKX,HOLDLOCK)
                ) UPDATE numbered SET [code]=rn");
                DB::statement("ALTER TABLE $table ALTER COLUMN [code] BIGINT NOT NULL");
                $constraint = 'nx_positive_'.md5($table);
                DB::statement("ALTER TABLE $table ADD CONSTRAINT [$constraint] CHECK ([code]>0)");
                Schema::table($name, fn (Blueprint $t) => $t->unique(['scope_id', 'code'], 'nx_'.$kind.'_code'));
                DB::insert("INSERT INTO $counters ([scope_id],[kind],[last_code]) SELECT [scope_id],?,MAX([code]) FROM $table GROUP BY [scope_id]", [$kind]);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            foreach (self::TABLES as $kind => $date) {
                $name = 'nexo_'.$kind;
                $table = DB::connection()->getQueryGrammar()->wrapTable($name);
                Schema::table($name, fn (Blueprint $t) => $t->dropUnique('nx_'.$kind.'_code'));
                $constraint = 'nx_positive_'.md5($table);
                DB::statement("ALTER TABLE $table DROP CONSTRAINT [$constraint]");
                DB::statement("ALTER TABLE $table DROP COLUMN [code]");
            }
            Schema::drop('nexo_code_counters');
        });
    }
};
