<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactImport extends Model
{
    use BelongsToClient;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['headers' => 'array', 'errors' => 'array'];
    }

    public function audience(): BelongsTo
    {
        return $this->belongsTo(Audience::class);
    }
}
