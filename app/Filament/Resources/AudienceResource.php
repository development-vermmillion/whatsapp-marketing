<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AudienceResource\Pages;
use App\Filament\Resources\AudienceResource\RelationManagers;
use App\Filament\Support\ImportCsv;
use App\Models\Audience;
use App\Support\Tenant;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class AudienceResource extends Resource
{
    protected static ?string $model = Audience::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Audience';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Tenant::clientSelect(),
            TextInput::make('name')->required()->maxLength(120)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('client_id', Tenant::clientId($get('client_id')))),
            Textarea::make('description')->rows(2)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $q) => $q->with('client')->withCount([
                'contacts',
                'contacts as subscribed_count' => fn ($c) => $c->where('status', 'subscribed'),
            ]))
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('client.name')->visible(fn () => Tenant::isSuper())->sortable(),
                Tables\Columns\TextColumn::make('contacts_count')->label('Contacts'),
                Tables\Columns\TextColumn::make('subscribed_count')->label('Subscribed'),
                Tables\Columns\TextColumn::make('created_at')->since()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('client_id')->label('Client')->relationship('client', 'name')->visible(fn () => Tenant::isSuper()),
            ])
            ->actions([
                Tables\Actions\Action::make('import')->label('Import CSV')->icon('heroicon-o-arrow-up-tray')
                    ->form(ImportCsv::schema())
                    ->action(fn (array $data, Audience $record) => ImportCsv::handle($data, $record)),
                Tables\Actions\EditAction::make()->label('Manage'),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ContactsRelationManager::class,
            RelationManagers\ImportsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAudiences::route('/'),
            'create' => Pages\CreateAudience::route('/create'),
            'edit' => Pages\EditAudience::route('/{record}/edit'),
        ];
    }
}
