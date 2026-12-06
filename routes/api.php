<?php

use Illuminate\Support\Facades\Route;

Route::get('/sample', fn () => response()->json([
    'message' => 'Hello from the athlete API',
    'status' => 'ok',
]))->name('api.sample');
