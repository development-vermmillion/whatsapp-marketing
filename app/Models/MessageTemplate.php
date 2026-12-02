<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use Illuminate\Database\Eloquent\Model;

class MessageTemplate extends Model
{
    use BelongsToClient;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'buttons' => 'array',
            'body_examples' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function hasMediaHeader(): bool
    {
        return in_array($this->header_type, ['image', 'video', 'document'], true);
    }

    public function getLabelAttribute(): string
    {
        return $this->name.' ('.$this->language.')';
    }
}
