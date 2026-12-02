<?php

namespace App\Support;

use App\Models\Client;
use Filament\Forms\Components\Select;

class Tenant
{
    public static function isSuper(): bool
    {
        return (bool) auth()->user()?->isSuperAdmin();
    }

    /** Client id to use for lookups: the logged-in client user's own client, else what the admin picked. */
    public static function clientId(?int $selected = null): ?int
    {
        $user = auth()->user();

        return ($user && ! $user->isSuperAdmin()) ? $user->client_id : $selected;
    }

    /** Client picker shown to super admins only; client users are bound to their own client automatically. */
    public static function clientSelect(): Select
    {
        return Select::make('client_id')
            ->label('Client')
            ->options(fn () => Client::orderBy('name')->pluck('name', 'id'))
            ->searchable()
            ->required()
            ->live()
            ->visible(fn () => static::isSuper());
    }
}
