<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_media', function (Blueprint $t) {
            $t->string('id', 80)->primary();
            $t->string('scope_id', 96);
            $t->string('contact_id', 148);
            $t->string('protocol', 148);
            $t->string('mime', 80);
            $t->string('filename', 180);
            $t->longText('payload');
            $t->index(['scope_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_media');
    }
};
