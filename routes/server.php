<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quarry\Http\Controllers\ContentController;
use Quarry\Http\Controllers\PlatformController;

// Mounted at /api/client/servers/{server}/extensions/quarry. The panel only checks that the
// user can see the server, so every action checks its own permission.
Route::get('/platform', [PlatformController::class, 'show']);
Route::put('/platform', [PlatformController::class, 'update']);
Route::get('/content', [ContentController::class, 'index']);
Route::post('/content/scan', [ContentController::class, 'scan']);
