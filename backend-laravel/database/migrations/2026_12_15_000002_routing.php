<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('itwan_routing', function (Blueprint $table) {
            $table->string('company_key', 96)->primary();
            $table->unsignedInteger('revision');
            $table->longText('policies');
            $table->string('updated_by', 96);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('itwan_routing');
    }
};
