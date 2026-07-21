<?php

namespace App\Traits\Gateways;

use App\Models\AffiliateHistory;
use App\Models\Deposit;
use App\Models\Gateway;
use App\Models\Setting;
use App\Models\User;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use App\Notifications\NewDepositNotification;
use App\Helpers\Core as Helper;
use App\Models\Report;

trait ExpfyPayTrait
{
    /**
     * @var $uri
     * @var $clienteId
     * @var $clienteSecret
     */
    protected static string $uri;
    protected static string $clienteId;
    protected static string $clienteSecret;
    protected static string $statusCode;
    protected static string $errorBody;

    /**
     * Generate Credentials
     * Metodo para gerar credenciais
     * @return void
     */
    private static function generateCredentials()
    {
        $setting = Gateway::first();

        if (!empty($setting)) {
            self::$uri = $setting->expfypay_uri;
            self::$clienteId = $setting->expfypay_cliente_id;
            self::$clienteSecret = $setting->expfypay_cliente_secret;

            return true;
        }

        return false;
    }

    /**
     * Request QRCODE
     * Metodo para solicitar uma QRCODE PIX
     */
    public static function requestQrcode($request)
    {
        if (self::generateCredentials()) {
            $setting = Helper::getSetting();
            $rules = [
                'amount' => ['required', 'max:' . $setting->min_deposit, 'max:' . $setting->max_deposit],
                'cpf'    => ['required', 'max:255'],
            ];

            \Log::debug($setting);

            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }

            $parameters = [
                'amount' => Helper::amountPrepare($request->amount),
                'description' => 'Depósito na plataforma',
                'customer' => [
                    'name' => auth('api')->user()->name,
                    'document' => Helper::soNumero($request->cpf),
                    'email' => auth('api')->user()->email
                ],
                'external_id' => auth('api')->user()->id,
                'callback_url' => url('/expfypay/callback')
            ];

            \Log::debug(json_encode($parameters));

            $response = Http::withHeaders([
                'X-Public-Key' => self::$clienteId,
                'X-Secret-Key' => self::$clienteSecret,
                'Content-Type' => 'application/json',
            ])->post(self::$uri . 'payments', $parameters);

            \Log::debug("Response: " . $response->body());

            if ($response->successful()) {
                $responseData = $response->json();

                self::generateTransaction($responseData['data']['transaction_id'], Helper::amountPrepare($request->amount)); /// gerando historico
                self::generateDeposit($responseData['data']['transaction_id'], Helper::amountPrepare($request->amount)); /// gerando deposito

                return [
                    'status' => true,
                    'idTransaction' => $responseData['data']['transaction_id'],
                    'qrcode' => $responseData['data']['qr_code']
                ];
            } else {
                self::$statusCode = $response->status();
                self::$errorBody = $response->body();
                \Log::error('Erro na requisição: ' . self::$errorBody);
                return false;
            }
        }
    }

    /**
     * @param $idTransaction
     * @param $amount
     * @return void
     */
    private static function generateDeposit($idTransaction, $amount)
    {
        Deposit::create([
            'payment_id' => $idTransaction,
            'user_id' => auth('api')->user()->id,
            'amount' => $amount,
            'type' => 'pix',
            'status' => 0
        ]);
    }

    /**
     * @param $idTransaction
     * @param $amount
     * @return void
     */
    private static function generateTransaction($idTransaction, $amount)
    {
        $setting = \Helper::getSetting();

        Transaction::create([
            'payment_id' => $idTransaction,
            'user_id' => auth('api')->user()->id,
            'payment_method' => 'pix',
            'price' => $amount,
            'currency' => $setting->currency_code,
            'status' => 0,
            'accept_bonus' => true // Define se o usuário aceitou o bônus
        ]);
    }

    /**
     * @param $request
     * @return \Illuminate\Http\JsonResponse
     */
    public static function consultStatusTransaction($request)
    {
        $transaction = Transaction::where('payment_id', $request->idTransaction)->where('status', 1)->first();
        if (!empty($transaction)) {
            self::FinishTransaction($transaction->price, $transaction->user_id);
            return response()->json(['status' => 'PAID']);
        }

        return response()->json(['status' => 'NOPAID'], 400);
    }

    /**
     * @param $idTransaction
     * @return bool
     */
    public static function finalizePayment($idTransaction): bool
    {
        \Log::info('Finalizing payment for transaction: ' . $idTransaction);

        $transaction = Transaction::where('payment_id', $idTransaction)->where('status', 0)->first();
        $setting = \Helper::getSetting();

        if (!empty($transaction)) {
            $user = User::find($transaction->user_id);

            $wallet = Wallet::where('user_id', $transaction->user_id)->first();
            if (!empty($wallet)) {

                /// Adiciona o saldo principal (apenas o valor do depósito)
                $wallet->increment('balance', $transaction->price);
                \Log::info('Balance added: ' . $transaction->price);

                /// Aplica o bônus (se o usuário aceitou)
                if ($transaction->accept_bonus) {
                    $bonus = Helper::porcentagem_xn($setting->initial_bonus, $transaction->price);
                    $wallet->increment('balance', $bonus); // Adiciona o bônus diretamente ao saldo principal

                    if (!$setting->disable_rollover) {
                        $wallet->update(['balance_bonus_rollover' => $bonus * $setting->rollover]);
                    }
                }

                /// Rollover do depósito (apenas o valor do depósito, sem bônus)
                if ($setting->disable_rollover == false) {
                    $rolloverAmount = $transaction->price * intval($setting->rollover_deposit);
                    $wallet->increment('balance_deposit_rollover', $rolloverAmount);
                    \Log::info('Rollover added: ' . $rolloverAmount);
                }

                /// Acumular bônus VIP
                Helper::payBonusVip($wallet, $transaction->price);

                if ($transaction->update(['status' => 1])) {
                    $deposit = Deposit::where('payment_id', $idTransaction)->where('status', 0)->first();
                    if (!empty($deposit)) {

                        /// Fazer o depósito em CPA
                        $affHistoryCPA = AffiliateHistory::where('user_id', $user->id)
                            ->where('commission_type', 'cpa')
                            ->first();

                        \Log::info(json_encode($affHistoryCPA));
                        if (!empty($affHistoryCPA)) {
                            /// Faz uma soma de depósitos feitos pelo indicado
                            $affHistoryCPA->increment('deposited_amount', $transaction->price);

                            /// Verifica se já pode receber o CPA
                            $sponsorCpa = User::find($user->inviter);

                            \Log::info(json_encode($sponsorCpa));
                            /// Verifica se foi pago ou não
                            if (!empty($sponsorCpa) && $affHistoryCPA->status == 'pendente') {
                                \Log::info('Deposited Amount: ' . $affHistoryCPA->deposited_amount);
                                \Log::info('Affiliate Baseline: ' . $sponsorCpa->affiliate_baseline);
                                \Log::info('Amount: ' . $deposit->amount);

                                if ($affHistoryCPA->deposited_amount >= $sponsorCpa->affiliate_baseline || $deposit->amount >= $sponsorCpa->affiliate_baseline) {
                                    $walletCpa = Wallet::where('user_id', $affHistoryCPA->inviter)->first();
                                    \Log::info(json_encode($walletCpa));
                                    if (!empty($walletCpa)) {
                                        \Log::info('Affiliate CPA: ' . $sponsorCpa->affiliate_cpa);

                                        /// Paga o valor de CPA
                                        $walletCpa->increment('refer_rewards', $sponsorCpa->affiliate_cpa); /// coloca a comissão
                                        $affHistoryCPA->update(['status' => 1, 'commission_paid' => $sponsorCpa->affiliate_cpa]); /// desativa CPA
                                    }
                                }
                            }
                        }

                        if ($deposit->update(['status' => 1])) {
                            Report::create([
                                'user_id' => $user->id,
                                'description' => 'O usuário ' . $user->name . ' de ID:' . $user->id . ' Pagou um PIX no valor de: R$' . $transaction->price,
                                'page_url' => '',
                                'page_action' => 'Depósito Confirmado!'
                            ]);

                            return true;
                        }
                        return false;
                    }
                    return false;
                }

                return false;
            }
            return false;
        }
        return false;
    }

    /**
     * @param $price
     * @param $userId
     * @return void
     */
    public static function FinishTransaction($price, $userId)
    {
        $setting = Setting::first();
        $wallet = Wallet::where('user_id', $userId)->first();
        if (!empty($wallet)) {
            /// Rollover do depósito
            $wallet->update(['balance_deposit_rollover' => $price * $setting->rollover_deposit]);

            /// Acumular bônus VIP
            \Helper::payBonusVip($wallet, $price);
        }
    }

    /**
     * Make Payment
     *
     * @param array $array
     * @return false
     */
public static function MakePayment(array $array)
{
    if (self::generateCredentials()) {

        if (empty($array['pix_key'])) {
            \Log::error('Campo pix_key está vazio no array de parâmetros: ' . json_encode($array));
            return false;
        }

        $pixKey     = $array['pix_key'];
        $pixType    = self::FormatPixType($array['pix_type']); // Chamada estática corrigida
        $amount     = $array['amount'];
        $doc        = \Helper::soNumero($array['document']);

        // Gere o external_id no formato correto
        $externalId = 'EXP-' . $array['payment_id'] . '-' . time(); // Exemplo: TX-23-1695487200

        // Verifique se o pix_type está presente
        if (empty($pixType)) {
            \Log::error('Campo pix_type está vazio.');
            return false;
        }

        $parameters = [
            'amount' => floatval(\Helper::amountPrepare($amount)),
            'pix_key' => $pixKey,
            'pix_key_type' => 'CPF',
            'description' => 'Saque na plataforma',
            'callback_url' => url('/expfypay/callback'),
            'external_id' => $externalId // Enviando no formato correto
        ];

        \Log::info('Parâmetros enviados para a API: ' . json_encode($parameters));

        $response = Http::withHeaders([
            'X-Public-Key' => self::$clienteId,
            'X-Secret-Key' => self::$clienteSecret,
            'Content-Type' => 'application/json',
        ])->post(self::$uri . 'withdrawls', $parameters);

        \Log::info('API Response: ' . $response->body());

        if ($response->successful()) {
            $responseData = $response->json();

            if ($responseData['success']) {
                $withdrawal = Withdrawal::find($array['payment_id']);
                if (!empty($withdrawal)) {
                    // Use o withdrawal_id da resposta da API
                    $transactionId = $responseData['data']['withdrawal_id'];

                    // Atualize o saque com o external_id e o status
                    $withdrawal->update([
                        'payment_id' => $transactionId, // Salva o withdrawal_id no campo payment_id
                        'status' => 1,
                    ]);

                    return true;
                }
                return false;
            }
            return false;
        } else {
            \Log::error('API Error: ' . $response->body());
            return false;
        }
    }
    return false;
}
  private static function FormatPixType($type)
{
    switch ($type) {
        case 'email':
            return 'EMAIL';
        case 'document':
            return 'CPF';
        case 'cnpj':
            return 'CNPJ';
        case 'randomKey':
            return 'EVP';
        case 'phoneNumber':
            return 'PHONE';
        default:
            return 'EVP'; // Default to EVP if type is not recognized
    }
}
}