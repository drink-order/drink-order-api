<?php

use Illuminate\Support\Facades\Route;


Route::get('/', function () {
    return response()->json(['message' => 'Home route works']);
});

Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
});
