<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quarry\Http\Controllers\BrowseController;
use Quarry\Http\Controllers\ChangeController;
use Quarry\Http\Controllers\ContentController;
use Quarry\Http\Controllers\FileController;
use Quarry\Http\Controllers\PackController;
use Quarry\Http\Controllers\PlatformController;
use Quarry\Http\Controllers\PlayersController;
use Quarry\Http\Controllers\SettingsController;
use Quarry\Http\Middleware\UseLanguage;

// Mounted at /api/client/servers/{server}/extensions/quarry. The panel only checks that the
// user can see the server, so every action checks its own permission.
Route::middleware(UseLanguage::class)->group(function (): void {
    Route::get('/platform', [PlatformController::class, 'show']);
    Route::put('/platform', [PlatformController::class, 'update']);
    Route::get('/content', [ContentController::class, 'index']);
    Route::post('/content/scan', [ContentController::class, 'scan']);
    Route::get('/content/updates', [ContentController::class, 'updates']);
    Route::post('/content/plan', [ChangeController::class, 'plan']);
    Route::post('/content/apply', [ChangeController::class, 'apply']);
    Route::delete('/content/change', [ChangeController::class, 'dismiss']);
    Route::post('/content/change/retry', [ChangeController::class, 'retry']);
    Route::post('/content/toggle', [FileController::class, 'toggle']);
    Route::post('/content/remove', [FileController::class, 'remove']);
    Route::get('/content/config', [FileController::class, 'config']);
    Route::post('/content/uploaded', [FileController::class, 'uploaded']);
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::put('/settings', [SettingsController::class, 'update']);
    Route::get('/players', [PlayersController::class, 'index']);
    Route::post('/players/{list}', [PlayersController::class, 'add']);
    Route::delete('/players/{list}', [PlayersController::class, 'remove']);
    Route::get('/packs', [PackController::class, 'search']);
    Route::get('/packs/{project}/versions', [PackController::class, 'versions'])->where('project', '[A-Za-z0-9_-]{1,64}');
    Route::post('/packs/plan', [PackController::class, 'plan']);
    Route::post('/packs/apply', [PackController::class, 'apply']);
    Route::post('/packs/removal/plan', [PackController::class, 'planRemoval']);
    Route::post('/packs/removal', [PackController::class, 'remove']);
    Route::get('/browse', [BrowseController::class, 'search']);
    Route::get('/projects/{project}/versions', [BrowseController::class, 'versions'])->where('project', '[A-Za-z0-9_-]{1,64}');
});
