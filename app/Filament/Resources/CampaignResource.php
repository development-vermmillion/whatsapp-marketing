<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CampaignResource\Pages;
use App\Filament\Resources\CampaignResource\RelationManagers;
use App\Models\Audience;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Services\CampaignService;
use App\Services\TemplateBuilder;
use App\Services\TestSender;
use App\Support\Tenant;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\Section as InfoSection;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    protected static ?string $navigationGroup = 'Messaging';

    protected static ?int $navigationSort = 1;

    public static function canEdit(Model $record): bool
    {
        return in_array($record->status, ['draft', 'scheduled', 'paused'], true);
    }

    private static function statusColor(): \Closure
    {
        return fn ($state) => match ($state) {
            'running' => 'info', 'completed' => 'success', 'paused', 'scheduled' => 'warning', 'cancelled' => 'danger', default => 'gray',
        };
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Campaign')->schema([
                Tenant::clientSelect()->afterStateUpdated(function (Set $set) {
                    $set('audience_id', null);
                    $set('message_template_id', null);
                    $set('variable_map', []);
                }),
                TextInput::make('name')->required()->maxLength(150),
                Select::make('audience_id')->label('Audience')->required()->searchable()
                    ->options(fn (Get $get) => Audience::where('client_id', Tenant::clientId($get('client_id')))->orderBy('name')->pluck('name', 'id'))
                    ->helperText('Only subscribed (not opted-out) contacts receive messages.'),
                Select::make('message_template_id')->label('Template (approved only)')->required()->searchable()->live()
                    ->options(fn (Get $get) => MessageTemplate::where('client_id', Tenant::clientId($get('client_id')))
                        ->where('status', 'approved')->orderBy('name')->get()->pluck('label', 'id'))
                    ->afterStateUpdated(function ($state, Set $set) {
                        $t = MessageTemplate::find($state);
                        $set('variable_map', $t ? array_map(fn ($k) => ['key' => $k, 'type' => 'fixed', 'value' => '', 'fallback' => ''], TemplateBuilder::keys($t)) : []);
                    }),
            ])->columns(2),

            Section::make('Template variables')
                ->description('Choose what fills each {{n}} placeholder. Fallback is used when a contact has no value.')
                ->visible(fn (Get $get) => filled($get('variable_map')))
                ->schema([
                    Repeater::make('variable_map')->label('')->addable(false)->deletable(false)->reorderable(false)->columns(4)
                        ->schema([
                            TextInput::make('key')->label('Placeholder')->readOnly(),
                            Select::make('type')->label('Fill with')->required()->live()->options([
                                'name' => 'Contact name', 'phone' => 'Contact phone',
                                'custom_field' => 'Custom field (CSV column)', 'fixed' => 'Fixed text',
                            ]),
                            TextInput::make('value')->label(fn (Get $get) => $get('type') === 'custom_field' ? 'Field name (CSV column)' : 'Text')
                                ->visible(fn (Get $get) => in_array($get('type'), ['custom_field', 'fixed'], true))
                                ->required(fn (Get $get) => $get('type') === 'fixed'),
                            TextInput::make('fallback')->label('Fallback if empty'),
                        ]),
                ]),

            Section::make('Header media')->visible(function (Get $get) {
                $t = MessageTemplate::find($get('message_template_id'));

                return $t?->hasMediaHeader() ?? false;
            })->schema([
                TextInput::make('header_media_url')->label('Image / video / document URL (overrides template default)')->url()->maxLength(1000),
            ]),

            Section::make('Schedule & batching')->schema([
                DateTimePicker::make('scheduled_at')->label('Start at')->seconds(false)
                    ->helperText('Empty = starts as soon as you press Start.'),
                TextInput::make('batch_size')->label('Messages per batch')->numeric()->minValue(1)
                    ->helperText('Empty = client / global default.'),
                TextInput::make('batch_pause_minutes')->label('Pause between batches (min)')->numeric()->minValue(0)
                    ->helperText('Empty = client / global default.'),
            ])->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        $pct = fn ($part, $whole) => $whole > 0 ? round($part / $whole * 100, 1).'%' : '—';

        return $table
            ->modifyQueryUsing(fn (Builder $q) => $q->withStats()->with(['client', 'template', 'audience']))
            ->defaultSort('id', 'desc')
            ->poll('15s')
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('client.name')->visible(fn () => Tenant::isSuper()),
                Tables\Columns\TextColumn::make('audience.name')->label('Audience'),
                Tables\Columns\TextColumn::make('template.name')->label('Template'),
                Tables\Columns\TextColumn::make('status')->badge()->color(self::statusColor()),
                Tables\Columns\TextColumn::make('progress')->label('Sent')
                    ->state(fn (Campaign $r) => number_format($r->sent_count).' / '.number_format($r->total_count)),
                Tables\Columns\TextColumn::make('delivered_count')->label('Delivered')
                    ->description(fn (Campaign $r) => $pct($r->delivered_count, $r->sent_count)),
                Tables\Columns\TextColumn::make('read_count')->label('Read')
                    ->description(fn (Campaign $r) => $pct($r->read_count, $r->sent_count)),
                Tables\Columns\TextColumn::make('failed_count')->label('Failed')->color('danger'),
                Tables\Columns\TextColumn::make('scheduled_at')->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'draft' => 'Draft', 'scheduled' => 'Scheduled', 'running' => 'Running', 'paused' => 'Paused',
                    'completed' => 'Completed', 'cancelled' => 'Cancelled',
                ]),
                Tables\Filters\SelectFilter::make('client_id')->label('Client')->relationship('client', 'name')->visible(fn () => Tenant::isSuper()),
            ])
            ->actions([
                Tables\Actions\Action::make('start')->label('Start')->icon('heroicon-o-play')->color('success')
                    ->visible(fn (Campaign $r) => $r->status === 'draft')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Campaign $r) => 'Send "'.$r->template?->name.'" to '.number_format(
                        Contact::withoutGlobalScopes()->where('audience_id', $r->audience_id)->where('status', 'subscribed')->count()
                    ).' subscribed contacts in "'.$r->audience?->name.'"'.($r->scheduled_at?->isFuture() ? ' at '.$r->scheduled_at->format('d M Y H:i') : ' now').'?')
                    ->action(fn (Campaign $record) => self::run(fn () => app(CampaignService::class)->start($record), 'Campaign started / scheduled')),
                Tables\Actions\Action::make('pause')->label('Pause')->icon('heroicon-o-pause')->color('warning')
                    ->visible(fn (Campaign $r) => in_array($r->status, ['running', 'scheduled'], true))
                    ->action(fn (Campaign $record) => self::run(fn () => app(CampaignService::class)->pause($record), 'Campaign paused')),
                Tables\Actions\Action::make('resume')->label('Resume')->icon('heroicon-o-play')->color('success')
                    ->visible(fn (Campaign $r) => $r->status === 'paused')
                    ->action(fn (Campaign $record) => self::run(fn () => app(CampaignService::class)->resume($record), 'Campaign resumed')),
                Tables\Actions\ViewAction::make()->label('Report'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\Action::make('test')->label('Test send')->icon('heroicon-o-beaker')
                        ->visible(fn (Campaign $r) => (bool) $r->template?->isApproved())
                        ->form(function (Campaign $record) {
                            $defaults = collect($record->variable_map ?? [])->where('type', 'fixed')->pluck('value', 'key')->all();

                            return TestSender::schema($record->template, $defaults);
                        })
                        ->modalSubmitActionLabel('Send test')
                        ->action(function (array $data, Campaign $record) {
                            $data['media_url'] = $data['media_url'] ?? $record->header_media_url;
                            $r = TestSender::send($record->template, $data);
                            Notification::make()->title("Test: {$r['sent']} sent, {$r['failed']} failed")
                                ->body(implode("\n", $r['errors']) ?: 'Check delivery under Reports > Test sends.')
                                ->{$r['failed'] ? 'warning' : 'success'}()->send();
                        }),
                    Tables\Actions\Action::make('retry')->label('Retry failed messages')->icon('heroicon-o-arrow-path')
                        ->visible(fn (Campaign $r) => in_array($r->status, ['running', 'paused', 'completed'], true) && $r->failed_count > 0)
                        ->requiresConfirmation()
                        ->action(function (Campaign $record) {
                            try {
                                $n = app(CampaignService::class)->retryFailed($record);
                                Notification::make()->title("$n failed messages re-queued")->success()->send();
                            } catch (\RuntimeException $e) {
                                Notification::make()->title('Cannot retry')->body($e->getMessage())->danger()->send();
                            }
                        }),
                    Tables\Actions\Action::make('cancel')->label('Cancel campaign')->icon('heroicon-o-x-circle')->color('danger')
                        ->visible(fn (Campaign $r) => in_array($r->status, ['running', 'scheduled', 'paused'], true))
                        ->requiresConfirmation()->modalDescription('Unsent messages will not be sent. This cannot be undone.')
                        ->action(fn (Campaign $record) => self::run(fn () => app(CampaignService::class)->cancel($record), 'Campaign cancelled')),
                    Tables\Actions\Action::make('duplicate')->label('Duplicate')->icon('heroicon-o-document-duplicate')
                        ->action(fn (Campaign $record) => self::run(fn () => app(CampaignService::class)->duplicate($record), 'Draft copy created')),
                    Tables\Actions\DeleteAction::make(),
                ]),
            ]);
    }

    private static function run(\Closure $callback, string $success): void
    {
        try {
            $callback();
            Notification::make()->title($success)->success()->send();
        } catch (\RuntimeException $e) {
            Notification::make()->title('Not possible')->body($e->getMessage())->danger()->send();
        }
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            InfoSection::make('Campaign')->columns(3)->schema([
                TextEntry::make('name'),
                TextEntry::make('status')->badge()->color(self::statusColor()),
                TextEntry::make('client.name')->label('Client'),
                TextEntry::make('audience.name')->label('Audience'),
                TextEntry::make('template.name')->label('Template'),
                TextEntry::make('scheduled_at')->dateTime()->placeholder('—'),
                TextEntry::make('started_at')->dateTime()->placeholder('—'),
                TextEntry::make('completed_at')->dateTime()->placeholder('—'),
                TextEntry::make('last_error')->placeholder('—')->color('danger')->columnSpanFull(),
            ]),
            InfoSection::make('Delivery')->columns(4)->schema([
                TextEntry::make('s_total')->label('Recipients')->state(fn (Campaign $r) => number_format($r->stats()['total'])),
                TextEntry::make('s_pending')->label('Waiting to send')->state(fn (Campaign $r) => number_format($r->stats()['pending'])),
                TextEntry::make('s_sent')->label('Sent')->state(fn (Campaign $r) => number_format($r->stats()['sent'])),
                TextEntry::make('s_delivered')->label('Delivered')->state(fn (Campaign $r) => number_format($r->stats()['delivered'])),
                TextEntry::make('s_read')->label('Read')->state(fn (Campaign $r) => number_format($r->stats()['read'])),
                TextEntry::make('s_failed')->label('Failed')->color('danger')->state(fn (Campaign $r) => number_format($r->stats()['failed'])),
                TextEntry::make('s_skipped')->label('Skipped (opted out)')->state(fn (Campaign $r) => number_format($r->stats()['skipped'])),
            ]),
            InfoSection::make('Failure reasons')->schema([
                TextEntry::make('failures')->label('')->state(fn (Campaign $r) => $r->failureBreakdown())
                    ->listWithLineBreaks()->placeholder('No failures'),
            ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\RecipientsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCampaigns::route('/'),
            'create' => Pages\CreateCampaign::route('/create'),
            'view' => Pages\ViewCampaign::route('/{record}'),
            'edit' => Pages\EditCampaign::route('/{record}/edit'),
        ];
    }
}
