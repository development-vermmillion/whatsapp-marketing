<?php

namespace App\Filament\Pages;

use App\Models\Campaign;
use App\Models\Client;
use App\Support\Tenant;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class Reports extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.reports';

    protected static ?string $title = 'Campaign reports';

    public function table(Table $table): Table
    {
        $pct = fn ($part, $whole) => $whole > 0 ? round($part / $whole * 100, 1).'%' : '—';

        return $table
            ->query(Campaign::query()->withStats()->with(['client', 'template']))
            ->defaultSort('created_at', 'desc')
            ->poll('30s')
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('client.name')->visible(fn () => Tenant::isSuper()),
                Tables\Columns\TextColumn::make('template.name')->label('Template'),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => match ($state) {
                    'running' => 'info', 'completed' => 'success', 'paused', 'scheduled' => 'warning', 'cancelled' => 'danger', default => 'gray',
                }),
                Tables\Columns\TextColumn::make('total_count')->label('Recipients'),
                Tables\Columns\TextColumn::make('sent_count')->label('Sent'),
                Tables\Columns\TextColumn::make('delivered_count')->label('Delivered')
                    ->description(fn ($record) => $pct($record->delivered_count, $record->sent_count)),
                Tables\Columns\TextColumn::make('read_count')->label('Read')
                    ->description(fn ($record) => $pct($record->read_count, $record->sent_count)),
                Tables\Columns\TextColumn::make('failed_count')->label('Failed')->color('danger')
                    ->description(fn ($record) => $pct($record->failed_count, $record->total_count)),
                Tables\Columns\TextColumn::make('started_at')->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('client_id')->label('Client')
                    ->options(fn () => Client::orderBy('name')->pluck('name', 'id'))
                    ->visible(fn () => Tenant::isSuper()),
                Tables\Filters\SelectFilter::make('status')->options([
                    'draft' => 'Draft', 'scheduled' => 'Scheduled', 'running' => 'Running', 'paused' => 'Paused',
                    'completed' => 'Completed', 'cancelled' => 'Cancelled',
                ]),
                Tables\Filters\Filter::make('created')->form([
                    DatePicker::make('from'), DatePicker::make('until'),
                ])->query(fn (Builder $q, array $data) => $q
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                    ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->actions([
                Tables\Actions\Action::make('csv')->label('Download CSV')->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (Campaign $record) => route('exports.campaign', $record))->openUrlInNewTab(),
            ]);
    }
}
