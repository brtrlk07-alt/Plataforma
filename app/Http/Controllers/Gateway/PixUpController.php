<?php

namespace App\Http\Controllers\Gateway;

use App\Http\Controllers\Controller;
use App\Traits\Gateways\PixUpTrait;
use Illuminate\Http\Request;

class PixUpController extends Controller
{
    use PixUpTrait;

    /**
     * Gera o QR Code Pix (cash-in)
     * @param Request $request
     * @return array|\Illuminate\Http\JsonResponse
     */
    public function getQRCodePix(Request $request)
    {
        return self::pixUpRequestQrcode($request);
    }

    /**
     * Webhook - recebe a confirmação de pagamento da PixUp
     *
     * Formato real confirmado na documentação oficial (evento de pagamento / cash-in):
     * {
     *   "requestBody": {
     *     "transactionType": "RECEIVEPIX",
     *     "transactionId": "...",
     *     "external_id": "...",
     *     "amount": 15.00,
     *     "paymentType": "PIX",
     *     "status": "PAID",
     *     "dateApproval": "...",
     *     "creditParty": {...},
     *     "debitParty": {...}
     *   }
     * }
     *
     * Observação: a documentação da PixUp não descreve nenhum mecanismo de assinatura
     * (HMAC) para os webhooks. A validação aqui é feita conferindo se o external_id
     * recebido corresponde a uma transação pendente nossa - só assim o saldo é creditado.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function callbackMethod(Request $request)
    {
        $data = $request->all();
        \Log::info('PixUp webhook recebido: ' . json_encode($data));

        $body = $data['requestBody'] ?? $data;

        if (
            !empty($body['transactionType']) &&
            $body['transactionType'] === 'RECEIVEPIX' &&
            ($body['status'] ?? null) === 'PAID' &&
            !empty($body['external_id'])
        ) {
            if (self::pixUpFinalizePayment($body['external_id'])) {
                return response()->json([], 200);
            }
        }

        return response()->json([], 200);
    }

    /**
     * Consulta o status local da transação (fallback caso o webhook não chegue)
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function consultStatusTransactionPix(Request $request)
    {
        return self::pixUpConsultStatusTransaction($request);
    }
}
