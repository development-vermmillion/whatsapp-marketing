<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MessageTemplateResource\Pages;
use App\Models\MessageTemplate;
use App\Services\TemplateBuilder;
use App\Services\TemplateSync;
use App\Services\TestSender;
use App\Services\WhatsApp\WhatsAppClient;
use App\Support\Tenant;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class MessageTemplateResource extends Resource
{
    protected static ?string $model = MessageTemplate::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Messaging';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'message template';

    /** Content is locked once the template exists at Meta (Meta does not allow edits that way). */
    private static function locked(): \Closure
    {
        return fn (?MessageTemplate $record) => filled($record?->meta_template_id);
    }

    public static function form(Form $form): Form
    {
        $locked = self::locked();

        return $form->schema([
            Section::make('Template')->schema([
                Tenant::clientSelect()->disabled($locked),
                TextInput::make('name')->required()->maxLength(512)->disabled($locked)
                    ->regex('/^[a-z0-9_]+$/')
                    ->helperText('Lowercase letters, numbers and underscores only, e.g. diwali_offer_2026.')
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get) => $rule
                        ->where('client_id', Tenant::clientId($get('client_id')))->where('language', $get('language'))),
                TextInput::make('language')->required()->default('en')->maxLength(12)->disabled($locked)
                    ->helperText('Meta language code: en, en_US, hi, mr, ta, te, gu, bn…'),
                Select::make('category')->options(['MARKETING' => 'Marketing', 'UTILITY' => 'Utility'])
                    ->default('MARKETING')->required()->disabled($locked),
            ])->columns(2),

            Section::make('Header (optional)')->schema([
                Select::make('header_type')->label('Header type')->default('none')->live()->disabled($locked)
                    ->options(['none' => 'None', 'text' => 'Text', 'image' => 'Image', 'video' => 'Video', 'document' => 'Document']),
                TextInput::make('header_text')->maxLength(60)->live(onBlur: true)->disabled($locked)
                    ->visible(fn (Get $get) => $get('header_type') === 'text')->required(fn (Get $get) => $get('header_type') === 'text')
                    ->helperText('May contain one variable: {{1}}'),
                TextInput::make('header_example')->label('Header example value')->disabled($locked)
                    ->visible(fn (Get $get) => $get('header_type') === 'text' && count(TemplateBuilder::placeholders($get('header_text'))) > 0),
                TextInput::make('header_media_url')->label('Media URL (public https link)')->url()->maxLength(1000)
                    ->visible(fn (Get $get) => in_array($get('header_type'), ['image', 'video', 'document'], true))
                    ->helperText('Used as the sample when submitting to Meta and as the default file when sending. Campaigns can override it.'),
            ])->columns(2),

            Section::make('Body')->schema([
                Textarea::make('body')->required()->rows(6)->maxLength(1024)->live(onBlur: true)->disabled($locked)->columnSpanFull()
                    ->helperText('Use {{1}}, {{2}}… for variables (in order, no gaps). Max 1024 characters.'),
                Placeholder::make('vars')->label('Variables detected')->columnSpanFull()
                    ->content(fn (Get $get) => collect(TemplateBuilder::placeholders($get('body')))->map(fn ($n) => '{{'.$n.'}}')->implode(', ') ?: 'none'),
                Repeater::make('body_examples')->label('Example values (Meta requires one per variable)')
                    ->simple(TextInput::make('example')->required())
                    ->addActionLabel('Add example')->disabled($locked)->columnSpanFull()
                    ->visible(fn (Get $get) => count(TemplateBuilder::placeholders($get('body'))) > 0),
                TextInput::make('footer')->maxLength(60)->disabled($locked)->columnSpanFull(),
            ]),

            Section::make('Buttons (optional)')->collapsed()->schema([
                Repeater::make('buttons')->label('')->disabled($locked)->maxItems(10)->defaultItems(0)->columns(3)
                    ->addActionLabel('Add button')
                    ->schema([
                        Select::make('type')->required()->live()->options([
                            'quick_reply' => 'Quick reply', 'url' => 'Website URL', 'phone_number' => 'Call phone number',
                        ]),
                        TextInput::make('text')->label('Button label')->required()->maxLength(25),
                        TextInput::make('value')->label('URL / phone number')
                            ->visible(fn (Get $get) => in_array($get('type'), ['url', 'phone_number'], true))
                            ->required(fn (Get $get) => in_array($get('type'), ['url', 'phone_number'], true)),
                    ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $q) => $q->with('client'))
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('client.name')->visible(fn () => Tenant::isSuper()),
                Tables\Columns\TextColumn::make('language'),
                Tables\Columns\TextColumn::make('category')->badge()->color('gray'),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => match ($state) {
                    'approved' => 'success', 'pending', 'in_appeal' => 'warning', 'draft' => 'gray', default => 'danger',
                }),
                Tables\Columns\TextColumn::make('rejection_reason')->limit(40)->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('last_synced_at')->since()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'draft' => 'Draft', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'paused' => 'Paused',
                ]),
                Tables\Filters\SelectFilter::make('client_id')->label('Client')->relationship('client', 'name')->visible(fn () => Tenant::isSuper()),
            ])
            ->actions([
                Tables\Actions\Action::make('submit')->label('Submit to Meta')->icon('heroicon-o-paper-airplane')->color('success')
                    ->visible(fn (MessageTemplate $r) => $r->status === 'draft' && blank($r->meta_template_id))
                    ->requiresConfirmation()->modalDescription('Meta reviews the template (usually minutes to a day). You cannot edit the content afterwards.')
                    ->action(function (MessageTemplate $record) {
                        $client = $record->client;
                        if (! $client->waba_id || ! $client->access_token) {
                            Notification::make()->title('Add the WABA ID and access token on the client first')->danger()->send();

                            return;
                        }
                        $wa = new WhatsAppClient($client);
                        try {
                            $res = $wa->createTemplate(TemplateBuilder::metaPayload($record, $wa));
                        } catch (\Throwable $e) {
                            Notification::make()->title('Cannot submit')->body($e->getMessage())->danger()->send();

                            return;
                        }
                        if ($res['ok']) {
                            $record->update([
                                'meta_template_id' => $res['data']['id'] ?? null,
                                'status' => strtolower($res['data']['status'] ?? 'pending'),
                                'rejection_reason' => null, 'last_synced_at' => now(),
                            ]);
                            Notification::make()->title('Submitted to Meta')->success()->send();
                        } else {
                            Notification::make()->title('Meta rejected the request')->body("[{$res['code']}] {$res['message']}")->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('test')->label('Test send')->icon('heroicon-o-beaker')
                    ->visible(fn (MessageTemplate $r) => $r->isApproved())
                    ->form(fn (MessageTemplate $record) => TestSender::schema($record))
                    ->modalSubmitActionLabel('Send test')
                    ->action(function (array $data, MessageTemplate $record) {
                        $r = TestSender::send($record, $data);
                        Notification::make()->title("Test: {$r['sent']} sent, {$r['failed']} failed")
                            ->body(implode("\n", $r['errors']) ?: 'Check delivery under Reports > Test sends.')
                            ->{$r['failed'] ? 'warning' : 'success'}()->send();
                    }),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\Action::make('refresh')->label('Refresh status from Meta')->icon('heroicon-o-arrow-path')
                        ->visible(fn (MessageTemplate $r) => filled($r->meta_template_id))
                        ->action(function (MessageTemplate $record) {
                            try {
                                TemplateSync::run($record->client);
                                Notification::make()->title('Status refreshed')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title('Refresh failed')->body($e->getMessage())->danger()->send();
                            }
                        }),
                    Tables\Actions\Action::make('duplicate')->label('Duplicate as new draft')->icon('heroicon-o-document-duplicate')
                        ->action(function (MessageTemplate $record) {
                            $copy = $record->replicate(['meta_template_id', 'rejection_reason', 'last_synced_at']);
                            $copy->name = $record->name.'_v'.random_int(2, 99);
                            $copy->status = 'draft';
                            $copy->save();
                            Notification::make()->title('Draft created: '.$copy->name)->success()->send();
                        }),
                    Tables\Actions\Action::make('delete_meta')->label('Delete at Meta + locally')->icon('heroicon-o-trash')->color('danger')
                        ->visible(fn (MessageTemplate $r) => filled($r->meta_template_id))
                        ->requiresConfirmation()
                        ->action(function (MessageTemplate $record) {
                            $res = (new WhatsAppClient($record->client))->deleteTemplate($record->name);
                            if ($res['ok']) {
                                $record->delete();
                                Notification::make()->title('Template deleted')->success()->send();
                            } else {
                                Notification::make()->title('Meta refused')->body("[{$res['code']}] {$res['message']}")->danger()->send();
                            }
                        }),
                    Tables\Actions\DeleteAction::make()->label('Delete locally only'),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMessageTemplates::route('/'),
            'create' => Pages\CreateMessageTemplate::route('/create'),
            'edit' => Pages\EditMessageTemplate::route('/{record}/edit'),
        ];
    }
}
