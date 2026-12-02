<?php

namespace App\Models\Concerns;

use App\Models\Client;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Multi-client isolation. Logged-in client users only ever see rows of their own
 * client; super admins (and console/webhook code, which has no user) see everything.
 */
trait BelongsToClient
{
    protected static function bootBelongsToClient(): void
    {
        static::addGlobalScope('client', function (Builder $query) {
            $user = auth()->user();
            if ($user && ! $user->isSuperAdmin()) {
                $query->where($query->getModel()->getTable().'.client_id', $user->client_id ?: 0);
            }
        });

        static::creating(function ($model) {
            $user = auth()->user();
            if ($user && ! $user->isSuperAdmin() && $user->client_id) {
                $model->client_id = $user->client_id;
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
