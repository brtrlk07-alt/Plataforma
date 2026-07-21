<?php

namespace App\Traits\Gateways;

use App\Models\AffiliateHistory;
use App\Models\Deposit;
use App\Models\Gateway;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\NewDepositNotification;
use App\Helpers\Core as Helper;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

trait PixUpTrait
{
    protected static string $uri;
    protected static string $clientId;
    protected static string $clientSecret;

    /**
     * Carrega as credenciais da PixUp salvas na tabela `gateways`
     * @return bool
     */
    private static function pixUpGenerateCredentials(): bool
    {
        $setting = Gateway::first();

        if (empty($setting)) {
            return false;
        }

        $attributes = $setting->getAttributes();

        self::$uri          = rtrim($attributes['pixup_uri'] ?? 'https://api.pixupbr.com/v2/', '/') . '/';
        self::$clientId     = $attributes['pixup_client_id'] ?? '';
        self::$clientSecret = $attributes['pixup_client_secret'] ?? '';

        return true;
    }

    /**
     * Gera o access_token via Basic Auth (client_id:client_secret em base64)
     * Endpoint confirmado na documentação oficial: POST /v2/oauth/token
     * @return string|null
     */
    private static function pixUpGetAccessToken(): ?string
    {
        self::pixUpGenerateCredentials();

        $response = Http::withHeaders([
            'Authorization' => 'Basic ' . base64_encode(self::$clientId . ':' . self::$clientSecret),
        ])->post(self::$uri . 'oauth/token');

        if ($response->successful()) {
            return $response->json('access_token');
        }

        \Log::error('PixUp - erro ao gerar access token: ' . $response->body());
        return null;
    }

    /**
     * Gera uma cobrança Pix (cash-in) e devolve o QR Code
     * Endpoint confirmado: POST /v2/pix/qrcode
     * @param $request
     * @return array|\Illuminate\Http\JsonResponse
     */
    public static function pixUpRequestQrcode($request)
    {
        $setting = Helper::getSetting();
        $rules = [
            'amount' => ['required', 'max:' . $setting->min_deposit, 'max:' . $setting->max_deposit],
            'cpf'    => ['required', 'max:255'],
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }

        $token = self::pixUpGetAccessToken();
        if (!$token) {
            return ['status' => false];
        }

        // Geramos nosso próprio external_id - é ele que vai amarrar a transação
        // com a confirmação que chega no webhook (evita depender do ID interno da PixUp)
        $externalId = 'PIXUP-' . auth('api')->user()->id . '-' . time();

        $response = Http::withToken($token)->post(self::$uri . 'pix/qrcode', [
            'amount'        => floatval(Helper::amountPrepare($request->amount)),
            'external_id'   => $externalId,
            'postbackUrl'   => url('/pixup/callback'),
            'payerQuestion' => 'Depósito na plataforma',
            'payer'         => [
                'name'     => auth('api')->user()->name,
                'document' => Helper::soNumero($request->cpf),
            ],
        ]);

        if ($response->successful()) {
            $data = $response->json();

            self::pixUpGenerateTransaction($externalId, Helper::amountPrepare($request->amount)); /// gerando historico
            self::pixUpGenerateDeposit($externalId, Helper::amountPrepare($request->amount)); /// gerando deposito

            return [
                'status'        => true,
                'idTransaction' => $externalId,
                'qrcode'        => $data['qrcode'] ?? null,
            ];
        }

        \Log::error('PixUp - erro ao gerar cobrança: ' . $response->body());

        return ['status' => false];
    }

    /**
     * @param $idTransaction
     * @param $amount
     * @return void
     */
    private static function pixUpGenerateDeposit($idTransaction, $amount)
    {
        $userId = auth('api')->user()->id;
        $wallet = Wallet::where('user_id', $userId)->first();

        Deposit::create([
            'payment_id' => $idTransaction,
            'user_id'    => $userId,
            'amount'     => $amount,
            'type'       => 'pix',
            'currency'   => $wallet->currency,
            'symbol'     => $wallet->symbol,
            'status'     => 0,
        ]);
    }

    /**
     * @param $idTransaction
     * @param $amount
     * @return void
     */
    private static function pixUpGenerateTransaction($idTransaction, $amount)
    {
        $setting = Helper::getSetting();

        Transaction::create([
            'payment_id'     => $idTransaction,
            'user_id'        => auth('api')->user()->id,
            'payment_method' => 'pix',
            'price'          => $amount,
            'currency'       => $setting->currency_code,
            'accept_bonus'   => true,
            'status'         => 0,
        ]);
    }

    /**
     * Consulta LOCAL do status (não chama a API da PixUp - a PixUp não documenta
     * um endpoint de consulta, então o fluxo depende do webhook).
     * Segue o mesmo padrão já usado no EzzeBankTrait.
     * @param $request
     * @return \Illuminate\Http\JsonResponse
     */
    public static function pixUpConsultStatusTransaction($request)
    {
        $transaction = Transaction::where('payment_id', $request->idTransaction)->where('status', 1)->first();
        if (!empty($transaction)) {
            return response()->json(['status' => 'PAID']);
        }

        return response()->json(['status' => 'NOPAID'], 400);
    }

    /**
     * Credita o saldo do usuário quando o Pix é confirmado
     * @param $idTransaction
     * @return bool
     */
    public static function pixUpFinalizePayment($idTransaction): bool
    {
        $transaction = Transaction::where('payment_id', $idTransaction)->where('status', 0)->first();
        $setting     = Helper::getSetting();

        if (empty($transaction)) {
            return false;
        }

        $user   = User::find($transaction->user_id);
        $wallet = Wallet::where('user_id', $transaction->user_id)->first();

        if (empty($wallet)) {
            return false;
        }

        /// verifica se é o primeiro deposito, somente contando transações concluidas
        $checkTransactions = Transaction::where('user_id', $transaction->user_id)
            ->where('status', 1)
            ->count();

        if (empty($checkTransactions)) {
            if ($transaction->accept_bonus) {
                $bonus = Helper::porcentagem_xn($setting->initial_bonus, $transaction->price);
                $wallet->increment('balance_bonus', $bonus);

                if (!$setting->disable_rollover) {
                    $wallet->update(['balance_bonus_rollover' => $bonus * $setting->rollover]);
                }
            }
        }

        /// rollover deposito
        if (!$setting->disable_rollover) {
            $wallet->increment('balance_deposit_rollover', ($transaction->price * intval($setting->rollover_deposit)));
        }

        /// acumular bonus vip
        Helper::payBonusVip($wallet, $transaction->price);

        /// quando desativado o rollover, manda direto pra carteira de saque
        if ($setting->disable_rollover) {
            $wallet->increment('balance_withdrawal', $transaction->price);
        } else {
            $wallet->increment('balance', $transaction->price);
        }

        if (!$transaction->update(['status' => 1])) {
            return false;
        }

        $deposit = Deposit::where('payment_id', $idTransaction)->where('status', 0)->first();
        if (empty($deposit)) {
            return false;
        }

        /// cpa de afiliado
        $affHistoryCPA = AffiliateHistory::where('user_id', $user->id)
            ->where('commission_type', 'cpa')
            ->first();

        if (!empty($affHistoryCPA)) {
            $affHistoryCPA->increment('deposited_amount', $transaction->price);
            $sponsorCpa = User::find($user->inviter);

            if (!empty($sponsorCpa) && $affHistoryCPA->status == 'pendente') {
                if ($affHistoryCPA->deposited_amount >= $sponsorCpa->affiliate_baseline || $deposit->amount >= $sponsorCpa->affiliate_baseline) {
                    $walletCpa = Wallet::where('user_id', $affHistoryCPA->inviter)->first();
                    if (!empty($walletCpa)) {
                        $walletCpa->increment('refer_rewards', $sponsorCpa->affiliate_cpa);
                        $affHistoryCPA->update(['status' => 1, 'commission_paid' => $sponsorCpa->affiliate_cpa]);
                    }
                }
            }
        }

        if (!$deposit->update(['status' => 1])) {
            return false;
        }

        $admins = User::where('role_id', 0)->get();
        foreach ($admins as $admin) {
            $admin->notify(new NewDepositNotification($user->name, $transaction->price));
        }

        return true;
    }
}
