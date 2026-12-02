<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Global key/value settings editable from Admin > Settings. Falls back to config/whatsapp.php defaults. */
class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected static ?array $all = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (static::$all === null) {
            try {
                static::$all = static::query()->pluck('value', 'key')->all();
            } catch (\Throwable) {
                static::$all = [];
            }
        }

        $value = static::$all[$key] ?? null;

        return ($value === null || $value === '')
            ? ($default ?? config('whatsapp.defaults.'.$key))
            : $value;
    }

    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
        static::$all = null;
    }
}
