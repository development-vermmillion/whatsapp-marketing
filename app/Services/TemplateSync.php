<?php

namespace App\Services;

use App\Models\Client;
use App\Models\MessageTemplate;
use App\Services\WhatsApp\WhatsAppClient;

/** Pulls templates (and their approval status) from Meta into the local database. */
class TemplateSync
{
    public static function run(Client $client): int
    {
        if (! $client->waba_id) {
            throw new \RuntimeException('This client has no WhatsApp Business Account ID.');
        }

        $wa = new WhatsAppClient($client);
        $after = null;
        $count = 0;

        do {
            $res = $wa->listTemplates($after);
            if (! $res['ok']) {
                throw new \RuntimeException($res['message'] ?? 'Could not fetch templates.');
            }
            foreach ($res['data']['data'] ?? [] as $row) {
                self::upsert($client, $row);
                $count++;
            }
            $after = $res['data']['paging']['cursors']['after'] ?? null;
            $hasNext = isset($res['data']['paging']['next']);
        } while ($hasNext && $after);

        return $count;
    }

    public static function upsert(Client $client, array $row): MessageTemplate
    {
        $headerType = 'none';
        $headerText = $body = $footer = null;
        $buttons = [];

        foreach ($row['components'] ?? [] as $c) {
            switch (strtoupper($c['type'] ?? '')) {
                case 'HEADER':
                    $format = strtolower($c['format'] ?? 'text');
                    if (in_array($format, ['text', 'image', 'video', 'document'], true)) {
                        $headerType = $format;
                        $headerText = $format === 'text' ? ($c['text'] ?? null) : null;
                    }
                    break;
                case 'BODY':
                    $body = $c['text'] ?? null;
                    break;
                case 'FOOTER':
                    $footer = $c['text'] ?? null;
                    break;
                case 'BUTTONS':
                    foreach ($c['buttons'] ?? [] as $b) {
                        $type = strtolower($b['type'] ?? '');
                        if (in_array($type, ['quick_reply', 'url', 'phone_number'], true)) {
                            $buttons[] = ['type' => $type, 'text' => $b['text'] ?? '', 'value' => $b['url'] ?? $b['phone_number'] ?? null];
                        }
                    }
                    break;
            }
        }

        return MessageTemplate::withoutGlobalScopes()->updateOrCreate(
            ['client_id' => $client->id, 'name' => $row['name'], 'language' => $row['language']],
            [
                'category' => strtoupper($row['category'] ?? 'MARKETING'),
                'status' => strtolower($row['status'] ?? 'pending'),
                'meta_template_id' => $row['id'] ?? null,
                'header_type' => $headerType,
                'header_text' => $headerText,
                'body' => $body ?? '',
                'footer' => $footer,
                'buttons' => $buttons ?: null,
                'rejection_reason' => $row['rejected_reason'] ?? null,
                'last_synced_at' => now(),
            ]
        );
    }
}
