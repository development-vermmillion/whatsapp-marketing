<?php

namespace App\Filament\Resources\AudienceResource\RelationManagers;

use App\Filament\Support\ImportCsv;
use App\Models\Contact;
use App\Services\PhoneNormalizer;
use Closure;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    protected static ?string $title = 'Contacts';

    public function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('name')->maxLength(150),
            TextInput::make('phone')->required()->label('WhatsApp number')
                ->helperText('With country code, or just the local number to use the default country code.')
                ->rules([
                    fn (RelationManager $livewire, ?Model $record): Closure => function (string $attribute, $value, Closure $fail) use ($livewire, $record) {
                        $phone = PhoneNormalizer::normalize($value);
                        if (! $phone) {
                            $fail('This is not a valid phone number.');

                            return;
                        }
                        $exists = Contact::withoutGlobalScopes()
                            ->where('audience_id', $livewire->getOwnerRecord()->getKey())
                            ->where('phone', $phone)
                            ->when($record, fn ($q) => $q->where('id', '!=', $record->getKey()))
                            ->exists();
                        if ($exists) {
                            $fail('This number already exists in the audience.');
                        }
                    },
                ]),
            Select::make('status')->options(['subscribed' => 'Subscribed', 'opted_out' => 'Opted out'])->default('subscribed')->required(),
            KeyValue::make('custom_fields')->label('Custom fields (usable as template variables)')
                ->keyLabel('Field')->valueLabel('Value')->columnSpanFull(),
        ])->columns(3);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('phone')
            ->columns([
                Tables\Columns\TextColumn::make('phone')->searchable(),
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn ($state) => $state === 'subscribed' ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('custom_fields')->label('Fields')
                    ->formatStateUsing(fn ($state) => is_array($state) ? implode(', ', array_keys($state)) : '')->limit(40),
                Tables\Columns\TextColumn::make('source')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(['subscribed' => 'Subscribed', 'opted_out' => 'Opted out']),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()->label('Add contact')
                    ->mutateFormDataUsing(fn (array $data) => $this->prepare($data, true)),
                Tables\Actions\Action::make('import')->label('Import CSV')->icon('heroicon-o-arrow-up-tray')
                    ->form(ImportCsv::schema())
                    ->action(fn (array $data) => ImportCsv::handle($data, $this->getOwnerRecord())),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->mutateFormDataUsing(fn (array $data) => $this->prepare($data, false)),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('optout')->label('Mark opted out')->icon('heroicon-o-no-symbol')
                        ->action(fn ($records) => $records->each->update(['status' => 'opted_out', 'opted_out_at' => now()]))
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\BulkAction::make('subscribe')->label('Mark subscribed')->icon('heroicon-o-check')
                        ->action(fn ($records) => $records->each->update(['status' => 'subscribed', 'opted_out_at' => null]))
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    private function prepare(array $data, bool $creating): array
    {
        $data['phone'] = PhoneNormalizer::normalize($data['phone']);
        $data['opted_out_at'] = ($data['status'] ?? 'subscribed') === 'opted_out' ? now() : null;
        if ($creating) {
            $data['client_id'] = $this->getOwnerRecord()->client_id;
            $data['source'] = 'manual';
        }

        return $data;
    }
}
