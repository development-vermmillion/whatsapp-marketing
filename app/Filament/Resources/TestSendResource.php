<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TestSendResource\Pages;
use App\Models\TestSend;
use App\Support\Tenant;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TestSendResource extends Resource
{
    protected static ?string $model = TestSend::class;

    protected static ?string $navigationIcon = 'heroicon-o-beaker';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'test send';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->poll('20s')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->dateTime()->label('When')->sortable(),
                Tables\Columns\TextColumn::make('client.name')->visible(fn () => Tenant::isSuper()),
                Tables\Columns\TextColumn::make('template.name')->label('Template'),
                Tables\Columns\TextColumn::make('phone'),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => match ($state) {
                    'read' => 'success', 'delivered' => 'info', 'failed' => 'danger', default => 'gray',
                }),
                Tables\Columns\TextColumn::make('error')->wrap()->limit(80),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListTestSends::route('/')];
    }
}
