<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quarry\Http\Controllers\BrowseController;
use Quarry\Http\Controllers\ChangeController;
use Quarry\Http\Controllers\ContentController;
use Quarry\Http\Controllers\FileController;
use Quarry\Http\Controllers\PlatformController;

// Mounted at /api/client/servers/{server}/extensions/quarry. The panel only checks that the
// user can see the server, so every action checks its own permission.
Route::get('/platform', [PlatformController::class, 'show']);
Route::put('/platform', [PlatformController::class, 'update']);
Route::get('/content', [ContentController::class, 'index']);
Route::post('/content/scan', [ContentController::class, 'scan']);
Route::get('/content/updates', [ContentController::class, 'updates']);
Route::post('/content/plan', [ChangeController::class, 'plan']);
Route::post('/content/apply', [ChangeController::class, 'apply']);
Route::delete('/content/change', [ChangeController::class, 'dismiss']);
Route::post('/content/toggle', [FileController::class, 'toggle']);
Route::post('/content/remove', [FileController::class, 'remove']);
Route::post('/content/uploaded', [FileController::class, 'uploaded']);
Route::get('/browse', [BrowseController::class, 'search']);
Route::get('/projects/{project}/versions', [BrowseController::class, 'versions'])->where('project', '[A-Za-z0-9_-]{1,64}');
