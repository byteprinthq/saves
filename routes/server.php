<?php

use Illuminate\Support\Facades\Route;
use Saves\SavesController as Saves;

Route::get('/', [Saves::class, 'page']);
Route::get('/now', [Saves::class, 'now']);
Route::get('/preview', [Saves::class, 'preview']);
Route::post('/copy', [Saves::class, 'copy']);
Route::post('/rename', [Saves::class, 'rename']);
Route::post('/switch', [Saves::class, 'switch']);
Route::post('/create', [Saves::class, 'create']);
Route::post('/delete', [Saves::class, 'delete']);
Route::post('/wipe', [Saves::class, 'wipe']);
Route::post('/pack', [Saves::class, 'pack']);
Route::get('/packs/{job}', [Saves::class, 'link'])->whereNumber('job');
Route::post('/upload', [Saves::class, 'upload']);
Route::post('/import', [Saves::class, 'import']);
Route::post('/kept/{kept}', [Saves::class, 'back'])->whereNumber('kept');
Route::delete('/kept/{kept}', [Saves::class, 'forget'])->whereNumber('kept');
Route::post('/cancel', [Saves::class, 'cancel']);
Route::post('/plans', [Saves::class, 'plan']);
Route::delete('/plans/{plan}', [Saves::class, 'unplan'])->whereNumber('plan');
Route::post('/profile', [Saves::class, 'profile']);
