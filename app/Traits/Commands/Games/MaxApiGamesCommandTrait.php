<?php

namespace App\Traits\Commands\Games;

use App\Models\Game;
use App\Models\GamesKey;
use App\Models\Provider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

trait MaxApiGamesCommandTrait
{
    protected static $maxApiCode;
    protected static $maxApiToken;
    protected static $maxApiEndpointCmd = 'https://maxapigames.com/api/v2';

    public static function getMaxApiCredentials(): bool
    {
        $setting = GamesKey::first();

        self::$maxApiCode  = $setting->getAttributes()['maxapigames_agent_code'];
        self::$maxApiToken = $setting->getAttributes()['maxapigames_agent_token'];

        return true;
    }

    public static function getProviderMaxApi()
    {
        if (self::getMaxApiCredentials()) {
            $response = Http::post(self::$maxApiEndpointCmd, [
                'method'      => 'provider_list',
                'agent_code'  => self::$maxApiCode,
                'agent_token' => self::$maxApiToken,
            ]);

            if ($response->successful()) {
                $data = $response->json();

                if (isset($data['providers'])) {
                    foreach ($data['providers'] as $provider) {
                        Provider::updateOrCreate(
                            ['code' => $provider['code']],
                            [
                                'name'         => $provider['name'],
                                'rtp'          => 90,
                                'status'       => $provider['status'] ?? 1,
                                'distribution' => 'maxapigames',
                            ]
                        );
                    }
                }
            }
        }
    }

    public static function getGamesMaxApi()
    {
        if (self::getMaxApiCredentials()) {
            $providers = Provider::where('distribution', 'maxapigames')->get();

            foreach ($providers as $provider) {
                $response = Http::post(self::$maxApiEndpointCmd, [
                    'method'        => 'game_list',
                    'agent_code'    => self::$maxApiCode,
                    'agent_token'   => self::$maxApiToken,
                    'provider_code' => $provider->code,
                ]);

                if ($response->successful()) {
                    $data = $response->json();

                    if (isset($data['games'])) {
                        foreach ($data['games'] as $game) {
                            $bannerUrl = $game['banner'];
                            if (!str_starts_with($bannerUrl, 'http')) {
                                $bannerUrl = 'https://maxapigames.com' . $bannerUrl;
                            }

                            $image = self::uploadFromUrlMaxApi($bannerUrl, $game['game_code']);

                            Game::updateOrCreate(
                                ['game_code' => $game['game_code']],
                                [
                                    'provider_id'  => $provider->id,
                                    'game_id'      => $game['game_code'],
                                    'game_name'    => $game['game_name'],
                                    'technology'   => 'html5',
                                    'distribution' => 'maxapigames',
                                    'rtp'          => 90,
                                    'cover'        => $image,
                                    'status'       => 1,
                                ]
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Normalizar nome para comparação
     */
    private static function normalizeName($name): string
    {
        $name = mb_strtolower(trim($name));
        // Remove caracteres especiais, mantém apenas letras e números
        $name = preg_replace('/[^a-z0-9]/', '', $name);
        return $name;
    }

    /**
     * Auto-mapear jogos existentes para MaxApiGames
     * 1. Busca TODOS os jogos da MaxApi (todos os provedores)
     * 2. Carrega TODOS os jogos do banco
     * 3. Compara por: código exato → nome normalizado exato → nome contém/similar
     */
    public static function mapGamesMaxApi(): array
    {
        $mapped = 0;
        $notFound = 0;
        $details = [];

        if (!self::getMaxApiCredentials()) {
            return ['mapped' => 0, 'not_found' => 0, 'error' => 'Credenciais não encontradas'];
        }

        // 1. Buscar TODOS os jogos da MaxApi agrupados por provedor
        $provResponse = Http::post(self::$maxApiEndpointCmd, [
            'method'      => 'provider_list',
            'agent_code'  => self::$maxApiCode,
            'agent_token' => self::$maxApiToken,
        ]);

        if (!$provResponse->successful()) {
            return ['mapped' => 0, 'not_found' => 0, 'error' => 'Falha ao buscar provedores da MaxApi'];
        }

        $maxApiProviders = $provResponse->json()['providers'] ?? [];

        // Montar lista completa de jogos MaxApi: [game_code => [name, provider_code, provider_name]]
        $maxApiGames = [];
        foreach ($maxApiProviders as $prov) {
            $response = Http::post(self::$maxApiEndpointCmd, [
                'method'        => 'game_list',
                'agent_code'    => self::$maxApiCode,
                'agent_token'   => self::$maxApiToken,
                'provider_code' => $prov['code'],
            ]);

            if (!$response->successful()) continue;

            $games = $response->json()['games'] ?? [];
            foreach ($games as $g) {
                $maxApiGames[] = [
                    'game_code'     => $g['game_code'],
                    'game_name'     => $g['game_name'] ?? '',
                    'provider_code' => $prov['code'],
                    'provider_name' => $prov['name'],
                    'normalized'    => self::normalizeName($g['game_name'] ?? ''),
                ];
            }
        }

        if (empty($maxApiGames)) {
            return ['mapped' => 0, 'not_found' => 0, 'error' => 'Nenhum jogo encontrado na MaxApi'];
        }

        // 2. Carregar TODOS os jogos do banco com provider
        $dbGames = Game::with('provider')->get();

        // Construir índices para busca rápida
        // Índice por nome normalizado dos jogos MaxApi
        $maxApiByNormName = [];
        $maxApiByCode = [];
        foreach ($maxApiGames as $mg) {
            $maxApiByCode[$mg['game_code']] = $mg;
            if (!empty($mg['normalized'])) {
                $maxApiByNormName[$mg['normalized']][] = $mg;
            }
        }

        // 3. Para cada jogo no banco, tentar encontrar correspondência na MaxApi
        foreach ($dbGames as $dbGame) {
            // Já tem mapeamento? Pular
            if (!empty($dbGame->game_id_maxapi)) {
                continue;
            }

            $matched = null;

            // Tentativa 1: game_code ou game_id exato bate com um game_code da MaxApi
            if (isset($maxApiByCode[$dbGame->game_code])) {
                $matched = $maxApiByCode[$dbGame->game_code];
            } elseif (isset($maxApiByCode[$dbGame->game_id])) {
                $matched = $maxApiByCode[$dbGame->game_id];
            }

            // Tentativa 2: nome normalizado exato
            if (!$matched) {
                $dbNorm = self::normalizeName($dbGame->game_name);
                if (!empty($dbNorm) && isset($maxApiByNormName[$dbNorm])) {
                    $candidates = $maxApiByNormName[$dbNorm];
                    // Se tem provedor, filtrar pelo provedor
                    if ($dbGame->provider) {
                        $provNorm = self::normalizeName($dbGame->provider->name);
                        foreach ($candidates as $c) {
                            if (self::normalizeName($c['provider_name']) === $provNorm) {
                                $matched = $c;
                                break;
                            }
                        }
                    }
                    // Se não achou por provedor, pega o primeiro
                    if (!$matched) {
                        $matched = $candidates[0];
                    }
                }
            }

            // Tentativa 3: nome contém (um contém o outro)
            if (!$matched) {
                $dbNorm = self::normalizeName($dbGame->game_name);
                if (strlen($dbNorm) >= 4) { // só se nome tem pelo menos 4 chars pra evitar falso positivo
                    $bestScore = 0;
                    $bestMatch = null;
                    foreach ($maxApiGames as $mg) {
                        if (empty($mg['normalized']) || strlen($mg['normalized']) < 4) continue;

                        // Verificar se um contém o outro
                        if (str_contains($mg['normalized'], $dbNorm) || str_contains($dbNorm, $mg['normalized'])) {
                            // Calcular score de similaridade
                            similar_text($dbNorm, $mg['normalized'], $percent);

                            // Bonus se provedor bate
                            if ($dbGame->provider) {
                                $provMatch = str_contains(
                                    self::normalizeName($mg['provider_name']),
                                    self::normalizeName($dbGame->provider->name)
                                ) || str_contains(
                                    self::normalizeName($dbGame->provider->name),
                                    self::normalizeName($mg['provider_name'])
                                );
                                if ($provMatch) $percent += 20;
                            }

                            if ($percent > $bestScore) {
                                $bestScore = $percent;
                                $bestMatch = $mg;
                            }
                        }
                    }
                    // Só aceita match com score > 70%
                    if ($bestScore > 70 && $bestMatch) {
                        $matched = $bestMatch;
                    }
                }
            }

            // Tentativa 4: similar_text puro (>85% similaridade)
            if (!$matched) {
                $dbNorm = self::normalizeName($dbGame->game_name);
                if (strlen($dbNorm) >= 5) {
                    $bestScore = 0;
                    $bestMatch = null;
                    foreach ($maxApiGames as $mg) {
                        if (empty($mg['normalized'])) continue;
                        similar_text($dbNorm, $mg['normalized'], $percent);

                        // Bonus se provedor bate
                        if ($dbGame->provider && $percent > 60) {
                            $provMatch = str_contains(
                                self::normalizeName($mg['provider_name']),
                                self::normalizeName($dbGame->provider->name)
                            ) || str_contains(
                                self::normalizeName($dbGame->provider->name),
                                self::normalizeName($mg['provider_name'])
                            );
                            if ($provMatch) $percent += 15;
                        }

                        if ($percent > $bestScore) {
                            $bestScore = $percent;
                            $bestMatch = $mg;
                        }
                    }
                    if ($bestScore > 85 && $bestMatch) {
                        $matched = $bestMatch;
                    }
                }
            }

            if ($matched) {
                $dbGame->update(['game_id_maxapi' => $matched['game_code']]);
                $mapped++;
            } else {
                $notFound++;
            }
        }

        \Log::info("MaxApi mapping: mapped=$mapped, not_found=$notFound");

        return ['mapped' => $mapped, 'not_found' => $notFound];
    }

    private static function uploadFromUrlMaxApi($url, $name = null)
    {
        try {
            $client = new \GuzzleHttp\Client();
            $response = $client->get($url);

            if ($response->getStatusCode() === 200) {
                $fileContent = $response->getBody();

                $parsedUrl = parse_url($url);
                $pathInfo = pathinfo($parsedUrl['path']);
                $fileName = $name ?? $pathInfo['filename'];
                $extension = $pathInfo['extension'] ?? 'png';

                $fileName = 'maxapigames/' . $fileName . '.' . $extension;

                Storage::disk('public')->put($fileName, $fileContent);

                return $fileName;
            }

            return null;
        } catch (\Exception $e) {
            return null;
        }
    }
}
