<?php

use App\Http\Controllers\Gateway\PixUpController;
use Illuminate\Support\Facades\Route;

Route::prefix('pixup')
    ->group(function () {
        Route::post('qrcode-pix', [PixUpController::class, 'getQRCodePix']);
        Route::any('callback', [PixUpController::class, 'callbackMethod']);
        Route::post('consult-status-transaction', [PixUpController::class, 'consultStatusTransactionPix']);
    });
