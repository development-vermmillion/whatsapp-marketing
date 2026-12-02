<?php

namespace App\Services;

use App\Models\MessageTemplate;
use App\Services\WhatsApp\WhatsAppClient;

class TemplateBuilder
{
    /** @return int[] placeholder numbers found in a text, e.g. "Hi {{1}}, code {{2}}" => [1, 2] */
    public static function placeholders(?string $text): array
    {
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', (string) $text, $m);
        $numbers = array_values(array_unique(array_map('intval', $m[1])));
        sort($numbers);

        return $numbers;
    }

    /** @return string[] keys such as header.1, body.1, body.2 */
    public static function keys(MessageTemplate $t): array
    {
        $keys = [];
        if ($t->header_type === 'text') {
            foreach (self::placeholders($t->header_text) as $n) {
                $keys[] = "header.$n";
            }
        }
        foreach (self::placeholders($t->body) as $n) {
            $keys[] = "body.$n";
        }

        return $keys;
    }

    /** Clean a parameter value: Meta rejects empty values, newlines, tabs and long runs of spaces. */
    public static function clean(mixed $value): string
    {
        $v = trim((string) preg_replace('/\s+/', ' ', (string) $value));

        return $v === '' ? '-' : mb_substr($v, 0, 1000);
    }

    /**
     * Components array for the "send template" API call.
     *
     * @param  callable(string):mixed  $valueFor  receives a key such as "body.1" and returns its value
     */
    public static function sendComponents(MessageTemplate $t, callable $valueFor, ?string $mediaUrl = null): array
    {
        $components = [];

        if ($t->header_type === 'text') {
            $ph = self::placeholders($t->header_text);
            if ($ph) {
                $components[] = ['type' => 'header', 'parameters' => array_map(
                    fn ($n) => ['type' => 'text', 'text' => self::clean($valueFor("header.$n"))], $ph
                )];
            }
        } elseif ($t->hasMediaHeader()) {
            $url = $mediaUrl ?: $t->header_media_url;
            if (! $url) {
                throw new \RuntimeException('Header media URL is missing.');
            }
            $components[] = ['type' => 'header', 'parameters' => [
                ['type' => $t->header_type, $t->header_type => ['link' => $url]],
            ]];
        }

        $ph = self::placeholders($t->body);
        if ($ph) {
            $components[] = ['type' => 'body', 'parameters' => array_map(
                fn ($n) => ['type' => 'text', 'text' => self::clean($valueFor("body.$n"))], $ph
            )];
        }

        return $components;
    }

    /** Payload for POST /{waba}/message_templates (submit a template for Meta approval). */
    public static function metaPayload(MessageTemplate $t, WhatsAppClient $wa): array
    {
        $components = [];

        if ($t->header_type === 'text' && filled($t->header_text)) {
            $header = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $t->header_text];
            if (self::placeholders($t->header_text)) {
                $header['example'] = ['header_text' => [$t->header_example ?: 'Sample']];
            }
            $components[] = $header;
        } elseif ($t->hasMediaHeader()) {
            if (! $t->header_media_url) {
                throw new \RuntimeException('Add a sample header media URL first.');
            }
            $handle = $wa->uploadSampleMedia($t->header_media_url);
            if (! $handle) {
                throw new \RuntimeException('Could not upload the sample media. Check the URL and that the client has a Meta App ID.');
            }
            $components[] = ['type' => 'HEADER', 'format' => strtoupper($t->header_type), 'example' => ['header_handle' => [$handle]]];
        }

        $body = ['type' => 'BODY', 'text' => $t->body];
        $count = count(self::placeholders($t->body));
        if ($count) {
            $examples = array_values($t->body_examples ?? []);
            $examples = array_slice(array_pad($examples, $count, 'Sample'), 0, $count);
            $body['example'] = ['body_text' => [$examples]];
        }
        $components[] = $body;

        if (filled($t->footer)) {
            $components[] = ['type' => 'FOOTER', 'text' => $t->footer];
        }

        $buttons = [];
        foreach ($t->buttons ?? [] as $b) {
            $type = $b['type'] ?? 'quick_reply';
            $button = ['type' => strtoupper($type), 'text' => $b['text'] ?? ''];
            if ($type === 'url') {
                $button['url'] = $b['value'] ?? '';
            } elseif ($type === 'phone_number') {
                $button['phone_number'] = $b['value'] ?? '';
            }
            $buttons[] = $button;
        }
        if ($buttons) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return [
            'name' => $t->name,
            'language' => $t->language,
            'category' => $t->category,
            'components' => $components,
        ];
    }
}
