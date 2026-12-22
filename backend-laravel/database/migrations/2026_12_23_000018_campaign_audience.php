<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nexo_audience_events', function (Blueprint $t) {
            $t->string('scope_id', 150);
            $t->string('id', 100);
            $t->string('campaign', 100)->nullable();
            $t->string('batch', 100)->nullable();
            $t->string('actor', 150);
            $t->string('service', 150);
            $t->string('origin', 150);
            $t->text('details');
            $t->dateTime('created_at');
            $t->primary(['scope_id', 'id']);
        });
        Schema::table('nexo_marketing_choices', fn (Blueprint $t) => $t->string('import_id', 100)->nullable());
        Schema::create('nexo_recipient_data', function (Blueprint $t) {
            $t->string('scope_id', 150);
            $t->string('batch', 100);
            $t->string('contact', 150);
            $t->text('payload');
            $t->primary(['scope_id', 'batch', 'contact']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nexo_recipient_data');
        Schema::table('nexo_marketing_choices', fn (Blueprint $t) => $t->dropColumn('import_id'));
        Schema::dropIfExists('nexo_audience_events');
    }
};
