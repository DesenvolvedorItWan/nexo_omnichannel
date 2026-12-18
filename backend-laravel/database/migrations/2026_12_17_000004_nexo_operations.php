<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = json_decode(file_get_contents(database_path('nexo-schema.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($schema as $group => $tables) {
            foreach ($tables as $name => $spec) {
                Schema::create('nexo_'.$name, function (Blueprint $t) use ($name, $spec, $group) {
                    $pk = $spec['pk'];
                    if ($group === 'crm') {
                        $t->string('scope_id', 96);
                        array_unshift($pk, 'scope_id');
                    }
                    foreach ($spec['fields'] as $field => $type) {
                        $key = in_array($field, $pk, true);
                        $column = match ($type) {
                            'INTEGER' => $t->bigInteger($field),
                            'REAL' => $t->float($field, 53),
                            default => $key ? $t->string($field, intdiv(440, count($pk))) :
                                (in_array($field, ['email', 'contact_id', 'protocolo_id', 'wa_numero_id', 'setor_id', 'phone', 'atendente_id', 'lote', 'user_id', 'created_at', 'data', 'status', 'empresa_id', 'connector']) ? $t->string($field, 240) : $t->text($field))
                        };
                        if (! $key) {
                            $column->nullable();
                        }
                        if ($type === 'TEXT' && DB::getDriverName() === 'sqlsrv') {
                            $column->collation('Latin1_General_100_BIN2');
                        }
                    }
                    $t->primary($pk);
                    if ($name === 'auth_users') {
                        $t->unique('email');
                    }
                    if ($name === 'messages') {
                        $t->index(['scope_id', 'contact_id', 'created_at']);
                    }
                    if ($name === 'contacts') {
                        $t->index(['scope_id', 'phone']);
                    }
                    if ($name === 'painel_envios') {
                        $t->index(['scope_id', 'status', 'data']);
                    }
                    if ($name === 'atendimento_protocolos') {
                        $t->index(['scope_id', 'contact_id']);
                    }
                });
            }
        }
        Schema::create('nexo_imports', function (Blueprint $t) {
            $t->string('source', 96)->primary();
            $t->text('counts');
            $t->dateTime('imported_at');
        });
        Schema::create('nexo_incoming', function (Blueprint $t) {
            $t->string('fingerprint', 64)->primary();
            $t->string('scope_id', 96);
            $t->dateTime('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_incoming');
        Schema::dropIfExists('nexo_imports');
        foreach (json_decode(file_get_contents(database_path('nexo-schema.json')), true) as $tables) {
            foreach ($tables as $name => $_) {
                Schema::dropIfExists('nexo_'.$name);
            }
        }
    }
};
