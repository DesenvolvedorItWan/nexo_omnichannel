<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_template_media', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('scope_id', 96)->index();
            $t->string('owner', 128);
            $t->string('kind', 12);
            $t->string('mime', 64);
            $t->string('filename', 140);
            $t->string('sha256', 64);
            $t->bigInteger('bytes');
            $t->string('status', 20);
            $t->string('created_at', 40);
            $t->longText('audit');
        });
        Schema::create('nexo_template_parts', function (Blueprint $t) {
            $t->string('scope_id', 96);
            $t->string('token', 64);
            $t->integer('part');
            $t->longText('payload');
            $t->primary(['scope_id', 'token', 'part']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_template_parts');
        Schema::dropIfExists('nexo_template_media');
    }
};
