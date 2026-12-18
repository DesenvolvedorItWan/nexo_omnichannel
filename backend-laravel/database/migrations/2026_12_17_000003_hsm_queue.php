<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('itwan_hsm', function (Blueprint $table) {
            $table->id();
            $table->string('company_key', 96);
            $table->string('kind', 16);
            $table->string('reference', 192);
            $table->bigInteger('sequence_id');
            $table->string('batch_ref', 96)->nullable();
            $table->string('state', 48);
            $table->bigInteger('due_ms')->nullable();
            $table->longText('payload')->nullable();
            $table->string('reservation', 64)->nullable();
            $table->timestamps();
            $table->unique(['company_key', 'kind', 'reference'], 'itwan_hsm_identity');
            $table->index(['company_key', 'kind', 'state', 'due_ms'], 'itwan_hsm_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('itwan_hsm');
    }
};
