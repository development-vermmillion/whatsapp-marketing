<?php

namespace App\Filament\Resources\AudienceResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class ImportsRelationManager extends RelationManager
{
    protected static string $relationship = 'imports';

    protected static ?string $title = 'CSV import history';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->poll('10s')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->dateTime()->label('Uploaded'),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => match ($state) {
                    'completed' => 'success', 'failed' => 'danger', 'processing' => 'info', default => 'gray',
                }),
                Tables\Columns\TextColumn::make('total_rows')->label('Rows read'),
                Tables\Columns\TextColumn::make('imported_rows')->label('Imported / updated'),
                Tables\Columns\TextColumn::make('invalid_rows')->label('Invalid'),
                Tables\Columns\TextColumn::make('message')->wrap()->limit(60),
                Tables\Columns\TextColumn::make('errors')->label('First problems')
                    ->formatStateUsing(fn ($state) => is_array($state) ? implode(' | ', array_slice($state, 0, 3)) : '')
                    ->wrap()->limit(120),
            ]);
    }
}
