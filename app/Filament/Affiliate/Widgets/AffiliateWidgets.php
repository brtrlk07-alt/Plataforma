<?php

namespace App\Filament\Affiliate\Widgets;

use App\Models\AffiliateHistory;
use App\Models\User;
use App\Models\Wallet;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AffiliateWidgets extends BaseWidget
{
    protected static ?int $navigationSort = -2;

    /**
     * @return array|Stat[]
     */
    protected function getCards(): array
    {
        $inviterId      = auth()->user()->id;
        $usersIds       = User::where('inviter', $inviterId)->get()->pluck('id');
        $usersTotal     = User::where('inviter', $inviterId)->count();
        $comissaoTotal  = Wallet::whereIn('user_id', $usersIds)->sum('balance');
        $mycomission    = Wallet::where('user_id', $inviterId)->sum('refer_rewards');
        $confirmados    = AffiliateHistory::where('inviter', $inviterId)->sum('status');
        $totalDeposited = AffiliateHistory::where('inviter', $inviterId)->sum('deposited_amount');
        $rendaAff = AffiliateHistory::where('inviter', auth()->id())->sum('commission_paid');

        return [
            Stat::make('Saldo Disponível', \Helper::amountFormatDecimal($mycomission))
                ->description('Saldo Disponível para saque')
                ->color('success'),
            Stat::make('Rendimento Total', \Helper::amountFormatDecimal($rendaAff))
                ->description('Comissão total')
                ->color('success'),
            Stat::make('Cadastros', $usersTotal)
                ->description('Usuários cadastrados com meu link')
                ->color('success'),
            Stat::make('Depósitos Confirmados', $confirmados)
                ->description('Quantidade de depósitos confirmados')
                ->color('success'),
            Stat::make('Valor Total Depositado', \Helper::amountFormatDecimal($totalDeposited))
                ->description('Valor total depositado')
                ->color('success'),
        ];
    }

    /**
     * @return bool
     */
    public static function canView(): bool
    {
        return auth()->user()->hasRole('afiliado');
    }
}
