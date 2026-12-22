<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quarry\Http\Controllers\TextController;
use Quarry\Http\Middleware\UseLanguage;

// Mounted at /api/client/extensions/quarry.
Route::middleware(UseLanguage::class)->get('/texts', TextController::class);
