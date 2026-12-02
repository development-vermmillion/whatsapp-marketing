<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Client;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends campaigns in batches. Designed to be run every minute from cron:
 * each run takes one batch per running campaign (size/pause configurable), stays
 * under max_run_seconds, and resumes safely if interrupted.
 */
class CampaignDispatcher
{
    /** Meta error codes that mean the credentials/account are broken: pause instead of failing every row. */
    private const AUTH_CODES = ['190', '10', '200', '131031'];

    private float $deadline;

    public function run(): void
    {
        $lock = Cache::lock('wa-dispatch', 180);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->deadline = microtime(true) + max(5, (int) Setting::get('max_run_seconds'));
            $service = app(CampaignService::class);

            Campaign::withoutGlobalScopes()->where('status', 'scheduled')->where('scheduled_at', '<=', now())->get()
                ->each(fn (Campaign $c) => $service->activate($c));

            CampaignRecipient::withoutGlobalScopes()->where('status', 'processing')
                ->where('updated_at', '<', now()->subMinutes(max(2, (int) Setting::get('stale_processing_minutes'))))
                ->update(['status' => 'pending']);

            $campaigns = Campaign::withoutGlobalScopes()->where('status', 'running')
                ->where(fn ($q) => $q->whereNull('next_batch_at')->orWhere('next_batch_at', '<=', now()))
                ->orderBy('started_at')->get();

            foreach ($campaigns as $campaign) {
                if (microtime(true) >= $this->deadline) {
                    break;
                }
                $this->process($campaign);
            }
        } catch (\Throwable $e) {
            Log::error('wa:dispatch failed: '.$e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function process(Campaign $c): void
    {
        $client = Client::find($c->client_id);
        $template = MessageTemplate::withoutGlobalScopes()->find($c->message_template_id);

        if (! $client || ! $client->is_active || ! $client->isConfigured()) {
            $this->pause($c, 'Client is inactive or WhatsApp credentials are missing.');

            return;
        }
        if (! $template || ! $template->isApproved()) {
            $this->pause($c, 'Template is not approved.');

            return;
        }
        if (! $this->inWindow($client)) {
            return;
        }

        $size = (int) ($c->batch_size ?: $client->batch_size ?: Setting::get('batch_size'));
        if ($client->daily_limit) {
            $sentToday = CampaignRecipient::withoutGlobalScopes()->where('client_id', $client->id)
                ->where('sent_at', '>=', now()->startOfDay())->count();
            $left = $client->daily_limit - $sentToday;
            if ($left <= 0) {
                return;
            }
            $size = min($size, $left);
        }

        $ids = CampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $c->id)->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')->limit(max(1, $size))->pluck('id');

        if ($ids->isEmpty()) {
            $this->maybeComplete($c);

            return;
        }

        CampaignRecipient::withoutGlobalScopes()->whereIn('id', $ids)->where('status', 'pending')
            ->update(['status' => 'processing', 'updated_at' => now()]);

        $rows = CampaignRecipient::withoutGlobalScopes()->whereIn('id', $ids)->where('status', 'processing')->orderBy('id')->get();
        $wa = new WhatsAppClient($client);
        $delayUs = (int) ($client->send_delay_ms ?? Setting::get('send_delay_ms')) * 1000;
        $finished = true;

        foreach ($rows as $row) {
            if (microtime(true) >= $this->deadline) {
                $finished = false;
                CampaignRecipient::withoutGlobalScopes()->where('id', $row->id)->update(['status' => 'pending']);

                continue;
            }

            $result = $this->sendOne($c, $template, $wa, $row);

            if ($result === 'abort') {
                $finished = false;
                // return the rest of the claimed rows to the queue
                CampaignRecipient::withoutGlobalScopes()->whereIn('id', $ids)->where('status', 'processing')->update(['status' => 'pending']);
                break;
            }

            if ($delayUs > 0) {
                usleep($delayUs);
            }
        }

        if ($finished) {
            $pause = $c->batch_pause_minutes ?? $client->batch_pause_minutes ?? Setting::get('batch_pause_minutes');
            $c->update(['next_batch_at' => (int) $pause > 0 ? now()->addMinutes((int) $pause) : null]);
        }

        $this->maybeComplete($c->fresh());
    }

    /** @return string ok|retry|failed|skipped|abort */
    private function sendOne(Campaign $c, MessageTemplate $t, WhatsAppClient $wa, CampaignRecipient $r): string
    {
        $contact = $r->contact_id ? Contact::withoutGlobalScopes()->find($r->contact_id) : null;

        if (! $contact || $contact->status !== 'subscribed') {
            $r->update(['status' => 'skipped', 'error_message' => 'Contact removed or opted out.']);

            return 'skipped';
        }

        $rules = collect($c->variable_map ?? [])->keyBy('key');
        $valueFor = function (string $key) use ($rules, $contact) {
            $rule = $rules->get($key) ?? ['type' => 'fixed', 'value' => ''];
            $v = match ($rule['type'] ?? 'fixed') {
                'name' => $contact->name,
                'phone' => $contact->phone,
                'custom_field' => $contact->custom_fields[$rule['value'] ?? ''] ?? null,
                default => $rule['value'] ?? null,
            };

            return ($v === null || $v === '') ? ($rule['fallback'] ?? '') : $v;
        };

        try {
            $components = TemplateBuilder::sendComponents($t, $valueFor, $c->header_media_url);
        } catch (\Throwable $e) {
            $this->markFailed($r, 'config', $e->getMessage());

            return 'failed';
        }

        $res = $wa->sendTemplate($r->phone, $t->name, $t->language, $components);
        $attempts = $r->attempts + 1;

        if ($res['ok']) {
            $r->update([
                'status' => 'sent', 'attempts' => $attempts, 'wa_message_id' => $res['id'],
                'sent_at' => now(), 'error_code' => null, 'error_message' => null, 'available_at' => null,
            ]);

            return 'ok';
        }

        if (in_array((string) $res['code'], self::AUTH_CODES, true)) {
            $r->update(['status' => 'pending', 'error_code' => $res['code'], 'error_message' => $res['message']]);
            $this->pause($c, "WhatsApp rejected the credentials [{$res['code']}]: {$res['message']}");

            return 'abort';
        }

        if ($res['retryable'] && $attempts < (int) Setting::get('max_attempts')) {
            $r->update([
                'status' => 'pending', 'attempts' => $attempts,
                'available_at' => now()->addMinutes((int) Setting::get('retry_backoff_minutes') * $attempts),
                'error_code' => $res['code'], 'error_message' => $res['message'],
            ]);

            return 'retry';
        }

        $r->attempts = $attempts;
        $this->markFailed($r, (string) $res['code'], (string) $res['message']);

        return 'failed';
    }

    private function markFailed(CampaignRecipient $r, string $code, string $message): void
    {
        $r->update([
            'status' => 'failed', 'failed_at' => now(), 'attempts' => $r->attempts,
            'error_code' => $code, 'error_message' => mb_substr($message, 0, 480),
        ]);
    }

    private function maybeComplete(?Campaign $c): void
    {
        if (! $c || $c->status !== 'running') {
            return;
        }
        $open = CampaignRecipient::withoutGlobalScopes()->where('campaign_id', $c->id)->whereIn('status', ['pending', 'processing'])->exists();
        if (! $open) {
            $c->update(['status' => 'completed', 'completed_at' => now(), 'next_batch_at' => null]);
        }
    }

    private function pause(Campaign $c, string $why): void
    {
        $c->update(['status' => 'paused', 'last_error' => $why]);
    }

    private function inWindow(Client $client): bool
    {
        if (! $client->send_window_start || ! $client->send_window_end) {
            return true;
        }
        $now = now()->format('H:i:s');
        $start = $client->send_window_start;
        $end = $client->send_window_end;

        return $start <= $end ? ($now >= $start && $now <= $end) : ($now >= $start || $now <= $end);
    }
}
