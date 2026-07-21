<?php

namespace App\Traits\Providers;

use App\Helpers\Core as Helper;
use App\Models\Game;
use App\Models\GamesKey;
use App\Models\GGRGamesFiver;
use App\Models\Order;
use App\Models\User;
use App\Models\Wallet;
use App\Traits\Missions\MissionTrait;
use Illuminate\Support\Facades\Http;

trait MaxApiGamesTrait
{
    use MissionTrait;

    protected static $maxApiAgentCode;
    protected static $maxApiAgentToken;
    protected static $maxApiAgentSecret;
    protected static $maxApiEndpoint = 'https://maxapigames.com/api/v2';

    public static function getMaxApiCredentials(): bool
    {
        $setting = GamesKey::first();

        self::$maxApiAgentCode  = $setting->getAttributes()['maxapigames_agent_code'];
        self::$maxApiAgentToken = $setting->getAttributes()['maxapigames_agent_token'];
        self::$maxApiAgentSecret = $setting->getAttributes()['maxapigames_agent_secret'];

        return true;
    }

    public static function createUserMaxApi($userId)
    {
        if (self::getMaxApiCredentials()) {
            $response = Http::post(self::$maxApiEndpoint, [
                'method'      => 'user_create',
                'agent_code'  => self::$maxApiAgentCode,
                'agent_token' => self::$maxApiAgentToken,
                'user_code'   => $userId . '',
            ]);

            if ($response->successful()) {
                return true;
            }
            return false;
        }
        return false;
    }

    public static function GameLaunchMaxApi($provider_code, $game_code, $lang, $userId)
    {
        if (self::getMaxApiCredentials()) {
            $postArray = [
                'method'        => 'game_launch',
                'agent_code'    => self::$maxApiAgentCode,
                'agent_token'   => self::$maxApiAgentToken,
                'user_code'     => $userId . '',
                'game_code'     => $game_code,
                'callback_url'  => url('/maxapigames/callback'),
            ];

            $response = Http::post(self::$maxApiEndpoint, $postArray);

            if ($response->successful()) {
                $data = $response->json();

                if ($data['status'] == 0) {
                    if (isset($data['msg']) && $data['msg'] == 'INVALID_USER') {
                        if (self::createUserMaxApi($userId)) {
                            return self::GameLaunchMaxApi($provider_code, $game_code, $lang, $userId);
                        }
                    }
                    return $data;
                } else {
                    return $data;
                }
            } else {
                return false;
            }
        }
    }

    public static function getMaxApiBalance()
    {
        if (self::getMaxApiCredentials()) {
            $response = Http::post(self::$maxApiEndpoint, [
                'method'      => 'money_info',
                'agent_code'  => self::$maxApiAgentCode,
                'agent_token' => self::$maxApiAgentToken,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return $data['agent']['balance'] ?? 0;
            } else {
                return false;
            }
        }
    }

    public static function UpdateRTPMaxApi($rtp, $userCode = null)
    {
        if (self::getMaxApiCredentials()) {
            $postArray = [
                'method'      => 'control_rtp',
                'agent_code'  => self::$maxApiAgentCode,
                'agent_token' => self::$maxApiAgentToken,
                'rtp'         => $rtp,
            ];

            if ($userCode) {
                $postArray['user_code'] = $userCode . '';
            }

            Http::post(self::$maxApiEndpoint, $postArray);
        }
    }

    private static function GetBalanceInfoMaxApi($request)
    {
        $wallet = Wallet::where('user_id', $request->user_code)->where('active', 1)->first();
        if (!empty($wallet) && $wallet->total_balance > 0) {
            return response()->json([
                'status'       => 1,
                'user_balance' => $wallet->total_balance,
            ]);
        }

        return response()->json([
            'status'       => 0,
            'user_balance' => 0,
            'msg'          => 'INSUFFICIENT_USER_FUNDS',
        ]);
    }

    private static function SetTransactionMaxApi($request)
    {
        $data = $request->all();
        $wallet = Wallet::where('user_id', $request->user_code)->where('active', 1)->first();

        if (!empty($wallet) && isset($data['slot'])) {
            if ($data['game_type'] == 'slot' && isset($data['slot'])) {
                $game = Game::where('game_code', $data['slot']['game_code'])
                    ->orWhere('game_id_maxapi', $data['slot']['game_code'])
                    ->first();

                self::CheckMissionExist($request->user_code, $game, 'maxapigames');
                $transaction = self::PrepareTransactionsMaxApi(
                    $wallet,
                    $request->user_code,
                    $data['slot']['txn_id'],
                    $data['slot']['bet_money'],
                    $data['slot']['win_money'],
                    $data['slot']['game_code'],
                    $data['slot']['provider_code']
                );
                if ($transaction) {
                    $wallet = Wallet::where('user_id', $request->user_code)->where('active', 1)->first();
                    return response()->json([
                        'status'       => 1,
                        'user_balance' => $wallet->total_balance,
                    ]);
                } else {
                    return response()->json([
                        'status' => 0,
                        'msg'    => 'INSUFFICIENT_USER_FUNDS',
                    ]);
                }
            }

            if ($data['game_type'] == 'live' && isset($data['live'])) {
                $game = Game::where('game_code', $data['live']['game_code'])
                    ->orWhere('game_id_maxapi', $data['live']['game_code'])
                    ->first();

                self::CheckMissionExist($request->user_code, $game, 'maxapigames');
                $transaction = self::PrepareTransactionsMaxApi(
                    $wallet,
                    $request->user_code,
                    $data['live']['txn_id'],
                    $data['live']['bet_money'],
                    $data['live']['win_money'],
                    $data['live']['game_code'],
                    $data['live']['provider_code']
                );

                if ($transaction) {
                    $wallet = Wallet::where('user_id', $request->user_code)->where('active', 1)->first();
                    return response()->json([
                        'status'       => 1,
                        'user_balance' => $wallet->total_balance,
                    ]);
                } else {
                    return response()->json([
                        'status' => 0,
                        'msg'    => 'INSUFFICIENT_USER_FUNDS',
                    ]);
                }
            }
        }

        if (!empty($wallet) && isset($data['msg']) && $data['msg'] == 'Money change during the game.') {
            return response()->json([
                'status'       => 1,
                'user_balance' => $wallet->total_balance,
            ]);
        }
    }

    private static function PrepareTransactionsMaxApi($wallet, $userCode, $txnId, $betMoney, $winMoney, $gameCode, $providerCode)
    {
        $user = User::find($wallet->user_id);

        if (!empty($user)) {
            $typeAction  = 'bet';
            $changeBonus = 'balance';
            $bet = floatval($betMoney);
            $win = floatval($winMoney);

            if ($wallet->balance_bonus > $bet) {
                $wallet->decrement('balance_bonus', $bet);
                $changeBonus = 'balance_bonus';
            } elseif ($wallet->balance >= $bet) {
                $wallet->decrement('balance', $bet);
                $changeBonus = 'balance';
            } elseif ($wallet->balance_withdrawal >= $bet) {
                $wallet->decrement('balance_withdrawal', $bet);
                $changeBonus = 'balance_withdrawal';
            } else {
                return false;
            }

            if ($win > 0) {
                $typeAction = 'win';
                $transaction = self::CreateTransactionsMaxApi($userCode, time(), $txnId, $typeAction, $changeBonus, $win, 'maxapigames', $gameCode, $gameCode);

                if (!empty($transaction)) {
                    GGRGamesFiver::create([
                        'user_id'     => $userCode,
                        'provider'    => $providerCode,
                        'game'        => $gameCode,
                        'balance_bet' => $betMoney,
                        'balance_win' => $winMoney,
                        'currency'    => $wallet->currency,
                    ]);

                    Helper::generateGameHistory($user->id, $typeAction, $winMoney, $bet, $changeBonus, $txnId);

                    return response()->json([
                        'status'       => 1,
                        'user_balance' => $wallet->total_balance,
                    ]);
                }
            }

            $checkTransaction = Order::where('transaction_id', $txnId)->first();
            if (empty($checkTransaction)) {
                $checkTransaction = self::CreateTransactionsMaxApi($userCode, time(), $txnId, $typeAction, $changeBonus, $bet, 'maxapigames', $gameCode, $gameCode);
            }

            GGRGamesFiver::create([
                'user_id'     => $userCode,
                'provider'    => $providerCode,
                'game'        => $gameCode,
                'balance_bet' => $bet,
                'balance_win' => 0,
                'currency'    => $wallet->currency,
            ]);

            Helper::generateGameHistory($user->id, $typeAction, $winMoney, $bet, $changeBonus, $checkTransaction->transaction_id);

            return response()->json([
                'status'       => 1,
                'user_balance' => $wallet->total_balance,
            ]);
        }
    }

    public static function WebhooksMaxApi($request)
    {
        if (self::getMaxApiCredentials() && $request->agent_code == self::$maxApiAgentCode && $request->agent_secret == self::$maxApiAgentSecret) {
            switch ($request->method) {
                case 'user_balance':
                    return self::GetBalanceInfoMaxApi($request);
                case 'transaction':
                    return self::SetTransactionMaxApi($request);
                default:
                    return response()->json(['status' => 0]);
            }
        }

        return response()->json(['status' => 0, 'msg' => 'INVALID_AGENT']);
    }

    private static function CreateTransactionsMaxApi($playerId, $betReferenceNum, $transactionID, $type, $changeBonus, $amount, $providers, $game, $pn)
    {
        $order = Order::create([
            'user_id'        => $playerId,
            'session_id'     => $betReferenceNum,
            'transaction_id' => $transactionID,
            'type'           => $type,
            'type_money'     => $changeBonus,
            'amount'         => $amount,
            'providers'      => $providers,
            'game'           => $game,
            'game_uuid'      => $pn,
            'round_id'       => 1,
        ]);

        if ($order) {
            return $order;
        }

        return false;
    }
}
