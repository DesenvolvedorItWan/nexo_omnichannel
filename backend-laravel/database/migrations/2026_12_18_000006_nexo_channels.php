<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_channels', function (Blueprint $t) {
            $t->bigIncrements('channel_key');
            $t->string('scope_id', 96)->collation('Latin1_General_100_BIN2');
            $t->string('id', 220)->collation('Latin1_General_100_BIN2');
            $t->enum('type', ['whatsapp', 'instagram', 'webchat']);
            $t->string('provider', 48);
            $t->string('name', 300);
            $t->enum('status', ['draft', 'active', 'disabled', 'error'])->default('draft');
            $t->string('service_id', 220)->collation('Latin1_General_100_BIN2')->nullable();
            $t->longText('config');
            $t->json('settings');
            $t->json('capabilities');
            foreach (['last_webhook_at', 'last_error_at', 'token_expires_at', 'verified_at'] as $field) {
                $t->dateTime($field)->nullable();
            }
            $t->timestamps();
            $t->unique(['scope_id', 'type', 'id']);
            $t->index(['scope_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_channels');
    }
};
