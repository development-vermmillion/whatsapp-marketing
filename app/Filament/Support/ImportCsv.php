<?php

namespace App\Filament\Support;

use App\Models\Audience;
use App\Models\ContactImport;
use App\Services\ContactImporter;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;

/** Shared form + handler for "Import contacts from CSV". */
class ImportCsv
{
    public static function schema(): array
    {
        return [
            Placeholder::make('help')->label('')->content(new HtmlString(
                'First row must be the column names. Needs a <b>phone</b> column (also: mobile, whatsapp, number); '
                .'<b>name</b> is optional. Every other column is saved as a custom field you can use as a template variable. '
                .'<a href="'.route('sample.csv').'" class="underline" target="_blank">Download sample CSV</a>'
            )),
            FileUpload::make('file')->label('CSV file')
                ->disk('local')->directory('imports')->visibility('private')
                ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                ->maxSize(51200)->required(),
            TextInput::make('phone_column')->label('Phone column name (optional)')->helperText('Only if auto-detect fails.'),
            TextInput::make('name_column')->label('Name column name (optional)'),
            TextInput::make('default_country_code')->label('Country code for numbers without one (optional)')
                ->placeholder('Uses the global default (Settings)')->numeric(),
        ];
    }

    public static function handle(array $data, Audience $audience): void
    {
        $import = ContactImport::withoutGlobalScopes()->create([
            'client_id' => $audience->client_id,
            'audience_id' => $audience->id,
            'user_id' => auth()->id(),
            'file_path' => $data['file'],
            'phone_column' => $data['phone_column'] ?: null,
            'name_column' => $data['name_column'] ?: null,
            'default_country_code' => $data['default_country_code'] ?: null,
            'status' => 'pending',
        ]);

        $import = app(ContactImporter::class)->process($import, 20);

        if ($import->status === 'failed') {
            Notification::make()->title('Import failed')->body($import->message)->danger()->send();
        } elseif ($import->status === 'completed') {
            Notification::make()->title('Import finished')
                ->body("{$import->imported_rows} contacts imported/updated, {$import->invalid_rows} invalid rows skipped.")
                ->success()->send();
        } else {
            Notification::make()->title('Import started')
                ->body("{$import->imported_rows} contacts so far. The rest continues automatically in the background.")
                ->info()->send();
        }
    }
}
