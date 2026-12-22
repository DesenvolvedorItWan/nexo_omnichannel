<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $base = function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('scope_id', 96);
        };
        Schema::create('nexo_flows', function (Blueprint $t) use ($base) {
            $base($t);
            $t->string('code', 80);
            $t->unique(['scope_id', 'code']);
            $t->string('name', 160);
            $t->text('description')->nullable();
            $t->string('status', 20)->default('draft');
            $t->boolean('active')->default(false);
            $t->string('current_version_id', 64)->nullable();
            $t->string('created_by');
            $t->timestamps();
            $t->timestamp('archived_at')->nullable();
        });
        Schema::create('nexo_flow_versions', function (Blueprint $t) use ($base) {
            $base($t);
            $t->string('flow_id', 64);
            $t->integer('version');
            $t->unique(['scope_id', 'flow_id', 'version']);
            $t->longText('definition_json');
            $t->string('status', 20);
            $t->string('checksum', 64);
            $t->timestamp('published_at')->nullable();
            $t->string('published_by')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('nexo_flow_sessions', function (Blueprint $t) use ($base) {
            $base($t);
            $t->string('protocol_id', 220);
            $t->string('flow_id', 64);
            $t->string('flow_version_id', 64);
            $t->string('current_node_id', 80);
            $t->longText('variables_json');
            $t->boolean('is_open')->default(true);
            $t->string('status', 24);
            $t->integer('attempts')->default(0);
            $t->integer('steps')->default(0);
            $t->timestamp('last_input_at')->nullable();
            $t->timestamp('wait_until')->nullable();
            $t->index(['is_open', 'wait_until']);
            $t->longText('handoff_json')->nullable();
            $t->timestamps();
        });
        $table = DB::connection()->getQueryGrammar()->wrapTable('nexo_flow_sessions');
        DB::statement("CREATE UNIQUE INDEX nx_one_open_flow ON $table ([scope_id],[protocol_id]) WHERE [is_open]=1");
        Schema::create('nexo_flow_inputs', function (Blueprint $t) {
            $t->string('scope_id', 96);
            $t->string('fingerprint', 64);
            $t->primary(['scope_id', 'fingerprint']);
            $t->string('session_id', 64)->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('nexo_flow_global_variables', function (Blueprint $t) use ($base) {
            $base($t);
            $t->string('name', 64);
            $t->unique(['scope_id', 'name']);
            $t->enum('type', ['text', 'flow', 'agent']);
            $t->longText('value')->nullable();
            $t->string('flow_id', 64)->nullable();
            $t->string('agent_id')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('nexo_flow_traces', function (Blueprint $t) use ($base) {
            $base($t);
            $t->string('session_id', 64)->nullable();
            $t->string('node_id', 80)->nullable();
            $t->string('event', 40);
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        foreach (['flow_traces', 'flow_global_variables', 'flow_inputs', 'flow_sessions', 'flow_versions', 'flows'] as $name) {
            Schema::dropIfExists('nexo_'.$name);
        }
    }
};
