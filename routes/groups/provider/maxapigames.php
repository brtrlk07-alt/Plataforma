<?php

use App\Http\Controllers\Api\Games\GameController;
use Illuminate\Support\Facades\Route;

Route::prefix('maxapigames')
    ->group(function () {
        Route::any('callback', [GameController::class, 'webhookMaxApiMethod']);
    });
