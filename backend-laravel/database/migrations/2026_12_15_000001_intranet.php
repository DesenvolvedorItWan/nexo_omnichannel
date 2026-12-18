<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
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
        Schema::create('itwan_inbox_views', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('company_key', 96);
            $table->string('user_key', 96);
            $table->string('name', 50);
            $table->text('criteria');
            $table->unique(['company_key', 'user_key', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('itwan_inbox_views');
        Schema::dropIfExists('itwan_identities');
    }
};
