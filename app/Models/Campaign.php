<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Campaign extends Model
{
    use BelongsToClient;

    protected $guarded = [];

    protected ?array $statsCache = null;

    protected function casts(): array
    {
        return [
            'variable_map' => 'array',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'next_batch_at' => 'datetime',
        ];
    }

    public function audience(): BelongsTo
    {
        return $this->belongsTo(Audience::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /** Adds total_count, sent_count, delivered_count, read_count, failed_count columns for list/report tables. */
    public function scopeWithStats(Builder $query): Builder
    {
        return $query->withCount([
            'recipients as total_count',
            'recipients as sent_count' => fn ($q) => $q->whereNotNull('sent_at'),
            'recipients as delivered_count' => fn ($q) => $q->whereNotNull('delivered_at'),
            'recipients as read_count' => fn ($q) => $q->whereNotNull('read_at'),
            'recipients as failed_count' => fn ($q) => $q->where('status', 'failed'),
        ]);
    }

    public function stats(): array
    {
        if ($this->statsCache !== null) {
            return $this->statsCache;
        }

        $r = CampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $this->id)
            ->selectRaw("count(*) as total,
                coalesce(sum(status = 'pending'), 0) as pending,
                coalesce(sum(status = 'processing'), 0) as processing,
                coalesce(sum(sent_at is not null), 0) as sent,
                coalesce(sum(delivered_at is not null), 0) as delivered,
                coalesce(sum(read_at is not null), 0) as read_count,
                coalesce(sum(status = 'failed'), 0) as failed,
                coalesce(sum(status = 'skipped'), 0) as skipped")
            ->first();

        return $this->statsCache = [
            'total' => (int) $r->total,
            'pending' => (int) $r->pending + (int) $r->processing,
            'sent' => (int) $r->sent,
            'delivered' => (int) $r->delivered,
            'read' => (int) $r->read_count,
            'failed' => (int) $r->failed,
            'skipped' => (int) $r->skipped,
        ];
    }

    public function failureBreakdown(): array
    {
        return CampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $this->id)
            ->where('status', 'failed')
            ->selectRaw('error_code, error_message, count(*) as c')
            ->groupBy('error_code', 'error_message')
            ->orderByDesc('c')
            ->limit(10)
            ->get()
            ->map(fn ($r) => "[{$r->error_code}] {$r->error_message} — {$r->c}")
            ->all();
    }
}
