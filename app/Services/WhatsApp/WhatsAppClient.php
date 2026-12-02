<?php

namespace App\Services\WhatsApp;

use App\Models\Client;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;

/** Thin wrapper around the WhatsApp Cloud API (Graph API) for one client's credentials. */
class WhatsAppClient
{
    public function __construct(private Client $client)
    {
    }

    private function base(): string
    {
        $version = $this->client->api_version ?: Setting::get('api_version');

        return rtrim(config('whatsapp.graph_url'), '/').'/'.$version;
    }

    public function sendTemplate(string $to, string $name, string $language, array $components): array
    {
        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($components) {
            $template['components'] = $components;
        }

        return $this->call('POST', $this->client->phone_number_id.'/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /** Free-text message; only delivered inside the 24h customer-service window. */
    public function sendText(string $to, string $text): array
    {
        return $this->call('POST', $this->client->phone_number_id.'/messages', [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => $text],
        ]);
    }

    public function checkConnection(): array
    {
        return $this->call('GET', $this->client->phone_number_id, [
            'fields' => 'verified_name,display_phone_number,quality_rating',
        ]);
    }

    public function listTemplates(?string $after = null): array
    {
        $query = ['limit' => 100, 'fields' => 'id,name,language,category,status,components,rejected_reason'];
        if ($after) {
            $query['after'] = $after;
        }

        return $this->call('GET', $this->client->waba_id.'/message_templates', $query);
    }

    public function createTemplate(array $payload): array
    {
        return $this->call('POST', $this->client->waba_id.'/message_templates', $payload);
    }

    public function deleteTemplate(string $name): array
    {
        return $this->call('DELETE', $this->client->waba_id.'/message_templates', ['name' => $name]);
    }

    /** Uploads a sample file via the Resumable Upload API and returns the handle Meta needs for media-header templates. */
    public function uploadSampleMedia(string $url): ?string
    {
        $appId = $this->client->app_id;
        if (! $appId) {
            return null;
        }

        $file = Http::timeout(60)->get($url);
        if (! $file->successful()) {
            return null;
        }

        $bytes = $file->body();
        $mime = trim(explode(';', $file->header('Content-Type') ?: 'image/jpeg')[0]);
        $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'sample';
        $token = $this->client->access_token;

        $session = Http::withToken($token)->post($this->base()."/{$appId}/uploads?".http_build_query([
            'file_length' => strlen($bytes),
            'file_type' => $mime,
            'file_name' => $name,
        ]));
        $uploadId = $session->json('id');
        if (! $uploadId) {
            return null;
        }

        $upload = Http::withHeaders(['Authorization' => 'OAuth '.$token, 'file_offset' => '0'])
            ->withBody($bytes, $mime)
            ->post($this->base().'/'.$uploadId);

        return $upload->json('h');
    }

    /**
     * @return array{ok:bool,status:int,data:array,id:?string,code:?string,message:?string,retryable:bool}
     */
    private function call(string $method, string $path, array $data = []): array
    {
        $url = $this->base().'/'.ltrim($path, '/');

        try {
            $request = Http::withToken((string) $this->client->access_token)
                ->timeout((int) Setting::get('http_timeout'))
                ->acceptJson();

            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'DELETE' => $request->delete($url.'?'.http_build_query($data)),
                default => $request->asJson()->post($url, $data),
            };
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'id' => null, 'code' => 'network', 'message' => $e->getMessage(), 'retryable' => true];
        }

        $json = $response->json() ?? [];

        if ($response->successful()) {
            return [
                'ok' => true,
                'status' => $response->status(),
                'data' => $json,
                'id' => data_get($json, 'messages.0.id') ?? data_get($json, 'id'),
                'code' => null,
                'message' => null,
                'retryable' => false,
            ];
        }

        $code = (string) data_get($json, 'error.code', $response->status());
        $message = data_get($json, 'error.error_data.details') ?: data_get($json, 'error.message', 'HTTP '.$response->status());
        $retryCodes = array_map('trim', explode(',', (string) Setting::get('retryable_codes')));

        return [
            'ok' => false,
            'status' => $response->status(),
            'data' => $json,
            'id' => null,
            'code' => $code,
            'message' => mb_substr((string) $message, 0, 480),
            'retryable' => $response->status() >= 500 || $response->status() === 429 || in_array($code, $retryCodes, true),
        ];
    }
}
