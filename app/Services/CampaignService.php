<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;

class CampaignService
{
    /** Validates and starts (or schedules) a campaign. Returns 'running' or 'scheduled'. Throws RuntimeException if it cannot start. */
    public function start(Campaign $c): string
    {
        $this->validate($c);

        if ($c->scheduled_at && $c->scheduled_at->isFuture()) {
            $c->update(['status' => 'scheduled', 'last_error' => null]);

            return 'scheduled';
        }

        $this->activate($c);

        return 'running';
    }

    public function validate(Campaign $c): void
    {
        $c->loadMissing(['client', 'template', 'audience']);

        if (! $c->client?->is_active) {
            throw new \RuntimeException('The client is inactive.');
        }
        if (! $c->client->isConfigured()) {
            throw new \RuntimeException('The client has no WhatsApp Phone Number ID / access token yet.');
        }
        if (! $c->template || ! $c->template->isApproved()) {
            throw new \RuntimeException('The template is not approved by Meta yet.');
        }
        if ($c->template->hasMediaHeader() && ! ($c->header_media_url ?: $c->template->header_media_url)) {
            throw new \RuntimeException('This template needs a header media URL.');
        }
        $subscribed = Contact::withoutGlobalScopes()->where('audience_id', $c->audience_id)->where('status', 'subscribed')->count();
        if ($subscribed === 0) {
            throw new \RuntimeException('The audience has no subscribed contacts.');
        }
    }

    /** Builds the recipient list (once) and flips the campaign to running. */
    public function activate(Campaign $c): void
    {
        $exists = CampaignRecipient::withoutGlobalScopes()->where('campaign_id', $c->id)->exists();
        if (! $exists) {
            $this->populate($c);
        }

        $total = CampaignRecipient::withoutGlobalScopes()->where('campaign_id', $c->id)->count();

        $c->update([
            'status' => $total === 0 ? 'completed' : 'running',
            'started_at' => $c->started_at ?? now(),
            'completed_at' => $total === 0 ? now() : null,
            'next_batch_at' => null,
            'last_error' => $total === 0 ? 'Audience had no subscribed contacts.' : null,
        ]);
    }

    private function populate(Campaign $c): void
    {
        $now = now();

        $select = DB::table('contacts')
            ->where('audience_id', $c->audience_id)
            ->where('status', 'subscribed')
            ->selectRaw('? as campaign_id, client_id, id as contact_id, phone, ? as status, ? as created_at, ? as updated_at', [$c->id, 'pending', $now, $now]);

        DB::table('campaign_recipients')->insertUsing(
            ['campaign_id', 'client_id', 'contact_id', 'phone', 'status', 'created_at', 'updated_at'],
            $select
        );
    }

    public function pause(Campaign $c): void
    {
        $c->update(['status' => 'paused']);
    }

    public function resume(Campaign $c): void
    {
        $this->validate($c);
        $this->activate($c);
    }

    public function cancel(Campaign $c): void
    {
        $c->update(['status' => 'cancelled', 'completed_at' => now()]);
    }

    /** Puts failed recipients back in the queue (attempts reset) and resumes the campaign. */
    public function retryFailed(Campaign $c): int
    {
        $n = CampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $c->id)->where('status', 'failed')
            ->update(['status' => 'pending', 'attempts' => 0, 'available_at' => null, 'error_code' => null, 'error_message' => null, 'failed_at' => null]);

        if ($n > 0) {
            $this->validate($c);
            $c->update(['status' => 'running', 'completed_at' => null, 'next_batch_at' => null, 'last_error' => null]);
        }

        return $n;
    }

    public function duplicate(Campaign $c): Campaign
    {
        $copy = $c->replicate(['status', 'started_at', 'completed_at', 'next_batch_at', 'scheduled_at', 'last_error']);
        $copy->name = 'Copy of '.$c->name;
        $copy->status = 'draft';
        $copy->save();

        return $copy;
    }
}
