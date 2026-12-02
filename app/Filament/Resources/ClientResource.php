<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClientResource\Pages;
use App\Filament\Support\SuperAdminOnly;
use App\Models\Client;
use App\Services\TemplateSync;
use App\Services\WhatsApp\WhatsAppClient;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class ClientResource extends Resource
{
    use SuperAdminOnly;

    protected static ?string $model = Client::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Client')->schema([
                TextInput::make('name')->required()->maxLength(120),
                TextInput::make('slug')->unique(ignoreRecord: true)->helperText('Used in the webhook URL. Auto-generated if left empty.'),
                Toggle::make('is_active')->label('Active')->default(true)
                    ->helperText('Inactive clients cannot send; their running campaigns are paused automatically.'),
                Textarea::make('notes')->rows(2)->columnSpanFull(),
            ])->columns(2),

            Section::make('WhatsApp Cloud API (from Meta Business / developers.facebook.com)')->schema([
                TextInput::make('phone_number_id')->label('Phone Number ID'),
                TextInput::make('waba_id')->label('WhatsApp Business Account ID'),
                TextInput::make('app_id')->label('Meta App ID')->helperText('Only needed to submit templates with image/video/document headers.'),
                TextInput::make('display_phone')->label('Sender number (for display)'),
                TextInput::make('access_token')->label('Permanent access token (System User)')->password()->revealable()->columnSpanFull(),
                TextInput::make('app_secret')->label('App secret (verifies webhook signatures)')->password()->revealable(),
                TextInput::make('api_version')->label('Graph API version')->placeholder('Global default'),
                Placeholder::make('webhook_url')->label('Webhook callback URL (paste into Meta)')
                    ->content(fn (?Client $record) => $record?->webhook_url ?? 'Save the client first.'),
                TextInput::make('webhook_verify_token')->label('Webhook verify token (paste into Meta)')
                    ->suffixAction(FormAction::make('generate')->icon('heroicon-o-arrow-path')
                        ->action(fn (Set $set) => $set('webhook_verify_token', Str::random(32)))),
            ])->columns(2),

            Section::make('Sending controls for this client')
                ->description('Leave empty to use the global defaults from Settings.')
                ->schema([
                    TextInput::make('batch_size')->label('Messages per batch')->numeric()->minValue(1),
                    TextInput::make('batch_pause_minutes')->label('Pause between batches (min)')->numeric()->minValue(0),
                    TextInput::make('send_delay_ms')->label('Delay between messages (ms)')->numeric()->minValue(0),
                    TextInput::make('daily_limit')->label('Daily message limit')->numeric()->minValue(1)
                        ->helperText('Match your Meta messaging tier (e.g. 1000).'),
                    TimePicker::make('send_window_start')->label('Send only after')->seconds(false),
                    TimePicker::make('send_window_end')->label('Send only before')->seconds(false),
                ])->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('display_phone')->label('Sender'),
                Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
                Tables\Columns\IconColumn::make('configured')->label('API set')->boolean()
                    ->state(fn (Client $record) => $record->isConfigured()),
                Tables\Columns\TextColumn::make('audiences_count')->counts('audiences')->label('Audiences'),
                Tables\Columns\TextColumn::make('campaigns_count')->counts('campaigns')->label('Campaigns'),
            ])
            ->actions([
                Tables\Actions\Action::make('test')->label('Test connection')->icon('heroicon-o-signal')
                    ->action(function (Client $record) {
                        $res = (new WhatsAppClient($record))->checkConnection();
                        if ($res['ok']) {
                            Notification::make()->title('Connected')->success()
                                ->body(($res['data']['verified_name'] ?? '').' · '.($res['data']['display_phone_number'] ?? '').' · quality: '.($res['data']['quality_rating'] ?? 'n/a'))
                                ->send();
                        } else {
                            Notification::make()->title('Connection failed')->danger()->body("[{$res['code']}] {$res['message']}")->send();
                        }
                    }),
                Tables\Actions\Action::make('sync')->label('Sync templates')->icon('heroicon-o-arrow-path')
                    ->action(function (Client $record) {
                        try {
                            $n = TemplateSync::run($record);
                            Notification::make()->title("Synced $n templates from Meta")->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Sync failed')->danger()->body($e->getMessage())->send();
                        }
                    }),
                Tables\Actions\EditAction::make()->slideOver(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageClients::route('/')];
    }
}
