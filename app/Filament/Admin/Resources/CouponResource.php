<?php

namespace App\Filament\Admin\Resources;

use App\Models\Coupon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\BooleanColumn;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Forms\Components\Section;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Admin\Resources\CouponResource\Pages;

class CouponResource extends Resource
{
    protected static ?string $model = Coupon::class;

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    protected static ?string $navigationLabel = 'Cupons';

    protected static ?string $modelLabel = 'Cupom';

    protected static ?string $pluralModelLabel = 'Cupons';

    protected static ?string $navigationGroup = 'Promoções';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Informações do Cupom')
                    ->schema([
                        TextInput::make('code')
                            ->label('Código do Cupom')
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255)
                            ->placeholder('Ex: BONUS100')
                            ->columnSpan(1),

                        TextInput::make('bonus_amount')
                            ->label('Valor do Bônus (R$)')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->step(0.01)
                            ->placeholder('0.00')
                            ->columnSpan(1),

                        TextInput::make('usage_limit')
                            ->label('Limite de Usos')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->columnSpan(1),

                        DateTimePicker::make('expires_at')
                            ->label('Data de Expiração')
                            ->required()
                            ->minDate(now())
                            ->columnSpan(1),

                        Toggle::make('is_active')
                            ->label('Ativo')
                            ->default(true)
                            ->columnSpan(1),

                        Toggle::make('show_in_popup')
                            ->label('Exibir no Popup')
                            ->default(true)
                            ->helperText('Controla se o cupom aparece na seção "Cupons Disponíveis" do popup')
                            ->columnSpan(1),

                        Textarea::make('description')
                            ->label('Descrição')
                            ->placeholder('Descrição opcional do cupom')
                            ->columnSpan(2),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Código')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->weight('bold'),

                TextColumn::make('bonus_amount')
                    ->label('Valor do Bônus')
                    ->money('BRL')
                    ->sortable(),

                TextColumn::make('usage_stats')
                    ->label('Uso')
                    ->getStateUsing(fn (Coupon $record): string => "{$record->used_count}/{$record->usage_limit}")
                    ->badge()
                    ->color(fn (Coupon $record): string => 
                        $record->used_count >= $record->usage_limit ? 'danger' : 'success'
                    ),

                TextColumn::make('expires_at')
                    ->label('Expira em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->color(fn (Coupon $record): string => 
                        $record->expires_at < now() ? 'danger' : 'success'
                    ),

                BooleanColumn::make('is_active')
                    ->label('Ativo')
                    ->sortable(),

                BooleanColumn::make('show_in_popup')
                    ->label('Exibir no Popup')
                    ->sortable()
                    ->toggleable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->getStateUsing(function (Coupon $record): string {
                        if (!$record->is_active) return 'Inativo';
                        if ($record->expires_at < now()) return 'Expirado';
                        if ($record->used_count >= $record->usage_limit) return 'Esgotado';
                        return 'Disponível';
                    })
                    ->colors([
                        'success' => 'Disponível',
                        'warning' => 'Esgotado',
                        'danger' => ['Expirado', 'Inativo'],
                    ]),

                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->placeholder('Todos')
                    ->trueLabel('Ativos')
                    ->falseLabel('Inativos'),

                Filter::make('available')
                    ->label('Disponíveis')
                    ->query(fn (Builder $query): Builder => 
                        $query->where('is_active', true)
                              ->where('expires_at', '>', now())
                              ->whereColumn('used_count', '<', 'usage_limit')
                    ),

                Filter::make('expired')
                    ->label('Expirados')
                    ->query(fn (Builder $query): Builder => 
                        $query->where('expires_at', '<', now())
                    ),
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCoupons::route('/'),
            'create' => Pages\CreateCoupon::route('/create'),
            'edit' => Pages\EditCoupon::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::where('is_active', true)
            ->where('expires_at', '>', now())
            ->whereColumn('used_count', '<', 'usage_limit')
            ->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }
}