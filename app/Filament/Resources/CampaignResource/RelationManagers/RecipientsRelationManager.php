<?php

namespace App\Filament\Resources\CampaignResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class RecipientsRelationManager extends RelationManager
{
    protected static string $relationship = 'recipients';

    protected static ?string $title = 'Recipients & delivery';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('phone')
            ->poll('15s')
            ->defaultSort('id')
            ->columns([
                Tables\Columns\TextColumn::make('phone')->searchable(),
                Tables\Columns\TextColumn::make('contact.name')->label('Name')->searchable(),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => match ($state) {
                    'read' => 'success', 'delivered' => 'info', 'sent' => 'primary', 'failed' => 'danger', 'skipped' => 'warning', default => 'gray',
                }),
                Tables\Columns\TextColumn::make('attempts'),
                Tables\Columns\TextColumn::make('sent_at')->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('delivered_at')->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('read_at')->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('error_code')->label('Error'),
                Tables\Columns\TextColumn::make('error_message')->wrap()->limit(80),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'pending' => 'Pending', 'processing' => 'Processing', 'sent' => 'Sent', 'delivered' => 'Delivered',
                    'read' => 'Read', 'failed' => 'Failed', 'skipped' => 'Skipped',
                ]),
            ])
            ->headerActions([
                Tables\Actions\Action::make('export')->label('Download CSV')->icon('heroicon-o-arrow-down-tray')
                    ->url(fn () => route('exports.campaign', $this->getOwnerRecord()))->openUrlInNewTab(),
            ]);
    }
}
