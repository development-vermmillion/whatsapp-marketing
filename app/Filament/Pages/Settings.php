<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class Settings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.settings';

    public ?array $data = [];

    private const KEYS = [
        'default_country_code', 'api_version', 'batch_size', 'batch_pause_minutes', 'send_delay_ms',
        'max_run_seconds', 'max_attempts', 'retry_backoff_minutes', 'retryable_codes', 'stale_processing_minutes',
        'import_chunk_rows', 'http_timeout', 'optout_keywords', 'optin_keywords', 'optout_reply', 'optin_reply',
    ];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isSuperAdmin();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill(collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all());
    }

    public function form(Form $form): Form
    {
        return $form->statePath('data')->schema([
            Section::make('Sending (global defaults)')
                ->description('Each client and each campaign can override batch size, pause and delay. Empty fields fall back to built-in defaults.')
                ->schema([
                    TextInput::make('batch_size')->label('Messages per batch')->numeric()->minValue(1)
                        ->helperText('How many messages go out each time the scheduler runs (every minute).'),
                    TextInput::make('batch_pause_minutes')->label('Pause between batches (minutes)')->numeric()->minValue(0)
                        ->helperText('0 = next batch on the next scheduler run (about 1 minute).'),
                    TextInput::make('send_delay_ms')->label('Delay between messages (ms)')->numeric()->minValue(0)
                        ->helperText('Throttle to stay within Meta throughput limits.'),
                    TextInput::make('max_run_seconds')->label('Max seconds per scheduler run')->numeric()->minValue(5)
                        ->helperText('Keep below your host\'s PHP time limit (use ~20 if cron runs by URL).'),
                ])->columns(2),
            Section::make('Retries')->schema([
                TextInput::make('max_attempts')->label('Max send attempts per message')->numeric()->minValue(1),
                TextInput::make('retry_backoff_minutes')->label('Retry back-off (minutes × attempt)')->numeric()->minValue(1),
                Textarea::make('retryable_codes')->label('Retryable Meta error codes')->rows(2)->columnSpanFull()
                    ->helperText('Comma-separated. Network errors, HTTP 5xx and 429 are always retried. Other errors fail permanently.'),
                TextInput::make('stale_processing_minutes')->label('Release stuck messages after (minutes)')->numeric()->minValue(2),
            ])->columns(2),
            Section::make('Phone numbers & CSV import')->schema([
                TextInput::make('default_country_code')->label('Default country code')->helperText('e.g. 91. Added to 10-digit numbers.'),
                TextInput::make('import_chunk_rows')->label('CSV rows processed per run')->numeric()->minValue(100),
            ])->columns(2),
            Section::make('WhatsApp API')->schema([
                TextInput::make('api_version')->label('Graph API version')->helperText('e.g. v21.0. Clients can override.'),
                TextInput::make('http_timeout')->label('API timeout (seconds)')->numeric()->minValue(5),
            ])->columns(2),
            Section::make('Opt-out / opt-in replies')
                ->description('When a contact replies with one of these words, they are unsubscribed/re-subscribed automatically for that client.')
                ->schema([
                    TextInput::make('optout_keywords')->label('Opt-out keywords')->helperText('Comma-separated.'),
                    TextInput::make('optin_keywords')->label('Opt-in keywords')->helperText('Comma-separated.'),
                    Textarea::make('optout_reply')->label('Auto-reply after opt-out')->rows(2)->helperText('Leave empty to send nothing.'),
                    Textarea::make('optin_reply')->label('Auto-reply after opt-in')->rows(2),
                ])->columns(2),
        ]);
    }

    public function save(): void
    {
        foreach (self::KEYS as $key) {
            Setting::put($key, $this->data[$key] ?? null);
        }

        Notification::make()->title('Settings saved')->success()->send();
    }
}
