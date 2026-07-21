<?php

namespace App\Traits\Providers;

use App\Helpers\Core as Helper;
use App\Models\Game;
use App\Models\Provider;
use App\Models\GamesKey;
use App\Models\GGRGames;
use App\Models\Order;
use App\Models\User;
use App\Models\Wallet;
use App\Traits\Missions\MissionTrait;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

trait ExpfyTrait
{
    use MissionTrait;




    public static function GameLaunchExpfy($provider_code, $game_code, $lang, $userId)
    {
       

             

            $endpointwo = "https://api.expfy.online/api/v1/game_launch";


                $wallet = Wallet::where('user_id', $userId)->where('active', 1)->first();

                error_log($game_code);

                switch ($game_code) {
                case '40':
                    $gamename = "jungle-delight";
                    break;
                case '98':
                    $gamename = "fortune-ox";
                    break;
                case '63':
                    $gamename = "dragon-tiger-luck";
                    break;
                case '42':
                    $gamename = "ganesha-gold";
                    break;
                case '48':
                    $gamename = "double-fortune";
                    break;
                case '68':
                    $gamename = "fortune-mouse";
                    break;
                case '69':
                    $gamename = "bikini-paradise";
                    break;
                case '126':
                    $gamename = "fortune-tiger";
                    break;
                case '1543462':
                    $gamename = "fortune-rabbit";
                    break;
                case '1695365':
                    $gamename = "fortune-dragon";
                    break;
                case '1682240':
                    $gamename = "cash-mania";
                    break;
                case '1738001':
                    $gamename = "chicky-run";
                    break;
              case '1508783':
                $gamename = "wild-ape-3258";
                    break;
                case '1778752':
                $gamename = "futebol-fever";
                    break;
                case '1492288':
                $gamename = "pinata-wins";
                    break;
            }

                $postArray = [
                    "secretKey"    => 'secret_dRE5Q16ms4f7OkcdFOVSkPD8TNWwOAdC',
                    "agentToken"   => 'pub_YcULJQaUFfBZSTlxudvN36eS74SsblF8',
                    "user_code"     => $userId.'',
                    "provider_code" => $provider_code,
                    "game_code"     => $gamename,
                    "user_balance" => $wallet->total_balance,
                    "lang"          => $lang
                ];
                $wallet = Wallet::where('user_id', $userId)->where('active', 1)->first();


                $response = Http::post($endpointwo, $postArray);
                $data = $response->json();

                $data['launchUrl'] = $data['launch_url'];

            

            return $data;

        }

    }

 









?>