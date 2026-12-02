<?php

namespace App\Services;

use App\Models\MessageTemplate;
use App\Models\TestSend;
use App\Services\WhatsApp\WhatsAppClient;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

/** "Test shout": send a template to a few numbers right now, outside any campaign. */
class TestSender
{
    public static function schema(MessageTemplate $t, array $defaults = []): array
    {
        $fields = [
            Textarea::make('phones')->label('Test numbers')->rows(3)->required()
                ->helperText('One per line or comma-separated, max 10. Use the default country code or include it.'),
        ];

        $keys = TemplateBuilder::keys($t);
        if ($keys) {
            $fields[] = Repeater::make('values')->label('Variable values')
                ->schema([
                    TextInput::make('key')->label('Variable')->readOnly(),
                    TextInput::make('value')->label('Value')->required(),
                ])
                ->default(array_map(fn ($k) => ['key' => $k, 'value' => $defaults[$k] ?? 'Sample'], $keys))
                ->addable(false)->deletable(false)->reorderable(false)->columns(2);
        }

        if ($t->hasMediaHeader()) {
            $fields[] = TextInput::make('media_url')->label('Header media URL')->url()->default($t->header_media_url);
        }

        return $fields;
    }

    /** @return array{sent:int,failed:int,errors:string[]} */
    public static function send(MessageTemplate $t, array $data): array
    {
        $client = $t->client;
        $out = ['sent' => 0, 'failed' => 0, 'errors' => []];

        if (! $t->isApproved()) {
            return ['sent' => 0, 'failed' => 1, 'errors' => ['Template is not approved by Meta yet.']];
        }
        if (! $client->isConfigured()) {
            return ['sent' => 0, 'failed' => 1, 'errors' => ['Client WhatsApp credentials are missing.']];
        }

        $values = collect($data['values'] ?? [])->pluck('value', 'key')->all();
        $phones = collect(preg_split('/[\s,;]+/', (string) ($data['phones'] ?? ''), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($p) => PhoneNormalizer::normalize($p))
            ->filter()->unique()->take(10);

        $wa = new WhatsAppClient($client);

        foreach ($phones as $phone) {
            try {
                $components = TemplateBuilder::sendComponents($t, fn ($k) => $values[$k] ?? '-', $data['media_url'] ?? null);
                $res = $wa->sendTemplate($phone, $t->name, $t->language, $components);
            } catch (\Throwable $e) {
                $res = ['ok' => false, 'id' => null, 'code' => 'error', 'message' => $e->getMessage()];
            }

            TestSend::withoutGlobalScopes()->create([
                'client_id' => $client->id,
                'user_id' => auth()->id(),
                'message_template_id' => $t->id,
                'phone' => $phone,
                'status' => $res['ok'] ? 'sent' : 'failed',
                'wa_message_id' => $res['id'],
                'error' => $res['ok'] ? null : "[{$res['code']}] {$res['message']}",
                'sent_at' => $res['ok'] ? now() : null,
            ]);

            if ($res['ok']) {
                $out['sent']++;
            } else {
                $out['failed']++;
                $out['errors'][] = "$phone: [{$res['code']}] {$res['message']}";
            }
        }

        if ($phones->isEmpty()) {
            $out['failed'] = 1;
            $out['errors'][] = 'No valid phone numbers found.';
        }

        return $out;
    }
}
