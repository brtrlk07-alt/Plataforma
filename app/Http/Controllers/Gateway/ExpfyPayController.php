<?php

namespace App\Http\Controllers\Gateway;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Traits\Affiliates\AffiliateHistoryTrait;
use App\Traits\Gateways\ExpfyPayTrait;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use App\Helpers\Core as Helper;

class ExpfyPayController extends Controller
{
    use ExpfyPayTrait, AffiliateHistoryTrait;

    /**
     * @dev victormsalatiel
     * @param Request $request
     * @return null
     */
    public function getQRCodePix(Request $request)
    {
        return self::requestQrcode($request);
    }

    /**
     * Store a newly created resource in storage.
     * @return \Illuminate\Http\JsonResponse|void
     */
    public function callbackMethod(Request $request)
    {
        $data = $request->all();
        \Log::info('Callback received: ' . json_encode($data));

        if (isset($data['transaction_id']) && $data['status'] === 'completed') {
            \Log::info('Payment confirmed for transaction: ' . $data['transaction_id']);
            if (self::finalizePayment($data['transaction_id'])) {
                return response()->json([], 200);
            }
        }

        \Log::error('Invalid callback data: ' . json_encode($data));
        return response()->json(['error' => 'Invalid callback'], 400);
    }

    /**
     * Show the form for creating a new resource.
     * @dev victormsalatiel
     */
    public function consultStatusTransactionPix(Request $request)
    {
        return self::consultStatusTransaction($request);
    }

    /**
     * Display the specified resource.
     * @dev victormsalatiel
     */
public function withdrawalFromModal($id)
{
    $withdrawal = Withdrawal::find($id);

    if (!empty($withdrawal)) {
        // Verifique se o campo pix_key está presente
        if (empty($withdrawal->pix_key)) {
            \Log::error('Campo pix_key está vazio para o saque ID: ' . $id);
            Notification::make()
                ->title('Erro no saque')
                ->body('Chave PIX não encontrada para este saque.')
                ->danger()
                ->send();
            return back();
        }

        // Mapeie os parâmetros corretamente
        $parm = [
            'pix_key'    => $withdrawal->pix_key, // Usando o campo pix_key
            'pix_type'   => $withdrawal->tipo_chave,
            'amount'     => $withdrawal->amount,
            'document'   => $withdrawal->document,
            'payment_id' => $withdrawal->id // Passando o ID do saque como external_id
        ];

        \Log::info('Parâmetros mapeados: ' . json_encode($parm));

        // Chame o método MakePayment
        $resp = self::MakePayment($parm);

        if ($resp) {
            $withdrawal->update(['status' => 1]);
            Notification::make()
                ->title('Saque solicitado')
                ->body('Saque solicitado com sucesso')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title('Erro no saque')
                ->body('Erro ao solicitar o saque')
                ->danger()
                ->send();
        }

        return back();
    }

    Notification::make()
        ->title('Erro no saque')
        ->body('Saque não encontrado')
        ->danger()
        ->send();

    return back();
}
}