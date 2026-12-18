<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $file = public_path('nexo-ui/index.html');
    abort_unless(is_file($file), 503, 'Gere a interface de atendimento antes de publicar.');

    return response()->file($file, ['Cache-Control' => 'no-store']);
});
