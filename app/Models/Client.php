<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Client extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'access_token' => 'encrypted',
            'app_secret' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Client $client) {
            if (blank($client->slug)) {
                $client->slug = Str::slug($client->name).'-'.Str::lower(Str::random(4));
            }
            if (blank($client->webhook_verify_token)) {
                $client->webhook_verify_token = Str::random(32);
            }
        });
    }

    public function getWebhookUrlAttribute(): string
    {
        return url('/webhooks/whatsapp/'.$this->slug);
    }

    public function isConfigured(): bool
    {
        return filled($this->phone_number_id) && filled($this->access_token);
    }

    public function audiences(): HasMany
    {
        return $this->hasMany(Audience::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(MessageTemplate::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
