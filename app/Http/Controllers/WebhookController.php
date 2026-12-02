<?php

namespace App\Http\Controllers;

use App\Models\CampaignRecipient;
use App\Models\Client;
use App\Models\Contact;
use App\Models\InboundMessage;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Models\TestSend;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    private const RANK = ['pending' => 0, 'processing' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Meta's one-time webhook verification handshake. */
    public function verify(Request $request, string $slug)
    {
        $client = Client::where('slug', $slug)->firstOrFail();

        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        if ($mode === 'subscribe' && $client->webhook_verify_token && hash_equals($client->webhook_verify_token, $token)) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        abort(403);
    }

    public function handle(Request $request, string $slug)
    {
        $client = Client::where('slug', $slug)->firstOrFail();
        $raw = $request->getContent();

        if ($client->app_secret) {
            $expected = 'sha256='.hash_hmac('sha256', $raw, $client->app_secret);
            if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
                abort(403, 'Bad signature');
            }
        }

        $payload = json_decode($raw, true) ?: [];

        try {
            foreach ($payload['entry'] ?? [] as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    $field = $change['field'] ?? '';
                    $value = $change['value'] ?? [];

                    if ($field === 'messages') {
                        foreach ($value['statuses'] ?? [] as $status) {
                            $this->handleStatus($client, $status);
                        }
                        foreach ($value['messages'] ?? [] as $message) {
                            $this->handleInbound($client, $message);
                        }
                    } elseif ($field === 'message_template_status_update') {
                        $this->handleTemplateStatus($client, $value);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Always answer 200 so Meta does not disable the webhook; the error is logged.
            Log::error('WhatsApp webhook error: '.$e->getMessage());
        }

        return response('EVENT_RECEIVED', 200);
    }

    private function handleStatus(Client $client, array $status): void
    {
        $id = $status['id'] ?? null;
        $state = $status['status'] ?? null;
        if (! $id || ! $state) {
            return;
        }

        $at = isset($status['timestamp']) ? now()->setTimestamp((int) $status['timestamp']) : now();
        $error = $status['errors'][0] ?? null;

        $recipient = CampaignRecipient::withoutGlobalScopes()->where('client_id', $client->id)->where('wa_message_id', $id)->first();
        if ($recipient) {
            $recipient->fill($this->changes($recipient->status, $recipient->sent_at, $recipient->delivered_at, $recipient->read_at, $state, $at, $error));
            $recipient->save();
        }

        $test = TestSend::withoutGlobalScopes()->where('client_id', $client->id)->where('wa_message_id', $id)->first();
        if ($test) {
            $change = $this->changes($test->status, $test->sent_at, $test->delivered_at, $test->read_at, $state, $at, $error);
            unset($change['failed_at'], $change['error_code'], $change['error_message']);
            if ($state === 'failed') {
                $change['error'] = '['.($error['code'] ?? '?').'] '.($error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? 'Failed');
            }
            $test->fill($change);
            $test->save();
        }
    }

    private function changes(string $current, $sentAt, $deliveredAt, $readAt, string $state, $at, ?array $error): array
    {
        $out = [];

        if ($state === 'failed') {
            if ((self::RANK[$current] ?? 0) < 2) {
                $out['status'] = 'failed';
                $out['failed_at'] = $at;
                $out['error_code'] = (string) ($error['code'] ?? 'failed');
                $out['error_message'] = mb_substr((string) ($error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? 'Delivery failed'), 0, 480);
            }

            return $out;
        }

        if (! in_array($state, ['sent', 'delivered', 'read'], true)) {
            return $out;
        }

        $out['sent_at'] = $sentAt ?: $at;
        if (in_array($state, ['delivered', 'read'], true)) {
            $out['delivered_at'] = $deliveredAt ?: $at;
        }
        if ($state === 'read') {
            $out['read_at'] = $readAt ?: $at;
        }

        // never move a status backwards (webhooks can arrive out of order)
        if ((self::RANK[$state] ?? 0) > (self::RANK[$current] ?? 0) || $current === 'failed') {
            $out['status'] = $state;
        }

        return $out;
    }

    private function handleInbound(Client $client, array $message): void
    {
        $from = (string) ($message['from'] ?? '');
        $type = $message['type'] ?? 'unknown';
        $body = $message['text']['body']
            ?? $message['button']['text']
            ?? $message['interactive']['button_reply']['title']
            ?? $message['interactive']['list_reply']['title']
            ?? null;

        if ($from === '') {
            return;
        }

        InboundMessage::firstOrCreate(
            ['wa_message_id' => $message['id'] ?? null],
            [
                'client_id' => $client->id,
                'from_phone' => $from,
                'type' => $type,
                'body' => $body,
                'payload' => $message,
                'received_at' => isset($message['timestamp']) ? now()->setTimestamp((int) $message['timestamp']) : now(),
            ]
        );

        if ($body === null) {
            return;
        }

        $word = strtoupper(trim($body));
        $optOut = array_map('trim', explode(',', strtoupper((string) Setting::get('optout_keywords'))));
        $optIn = array_map('trim', explode(',', strtoupper((string) Setting::get('optin_keywords'))));

        if (in_array($word, $optOut, true)) {
            Contact::withoutGlobalScopes()->where('client_id', $client->id)->where('phone', $from)
                ->update(['status' => 'opted_out', 'opted_out_at' => now()]);
            $this->autoReply($client, $from, (string) Setting::get('optout_reply'));
        } elseif (in_array($word, $optIn, true)) {
            Contact::withoutGlobalScopes()->where('client_id', $client->id)->where('phone', $from)->where('status', 'opted_out')
                ->update(['status' => 'subscribed', 'opted_out_at' => null]);
            $this->autoReply($client, $from, (string) Setting::get('optin_reply'));
        }
    }

    private function autoReply(Client $client, string $to, string $text): void
    {
        if ($text !== '' && $client->isConfigured()) {
            (new WhatsAppClient($client))->sendText($to, $text);
        }
    }

    private function handleTemplateStatus(Client $client, array $value): void
    {
        $name = $value['message_template_name'] ?? null;
        $language = $value['message_template_language'] ?? null;
        if (! $name) {
            return;
        }

        $query = MessageTemplate::withoutGlobalScopes()->where('client_id', $client->id)->where('name', $name);
        if ($language) {
            $query->where('language', $language);
        }

        $query->update([
            'status' => strtolower($value['event'] ?? 'pending'),
            'rejection_reason' => $value['reason'] ?? null,
            'last_synced_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
