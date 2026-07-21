<?php




use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Gateway\ExpfyPayController;

Route::prefix('expfypay')
    ->group(function () {
        Route::post('qrcode-pix', [ExpfyPayController::class, 'getQRCodePix']);
        Route::any('callback', [ExpfyPayController::class, 'callbackMethod']);
        Route::post('consult-status-transaction', [ExpfyPayController::class, 'consultStatusTransactionPix']);

        Route::get('withdrawal/{id}', [ExpfyPayController::class, 'withdrawalFromModal'])->name('expfypay.withdrawal');
        Route::get('cancelwithdrawal/{id}', [ExpfyPayController::class, 'cancelWithdrawalFromModal'])->name('expfypay.cancelwithdrawal');
    });
