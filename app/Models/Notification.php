<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Notification extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['user_id', 'user_type', 'title', 'message', 'is_read'];

    /** Long names and notes are cut to fit, so a message is never a reason for the action itself to fail. */
    protected static function booted(): void
    {
        static::creating(function (Notification $notification) {
            $notification->title = \Illuminate\Support\Str::limit((string) $notification->title, 147, '...');
            $notification->message = \Illuminate\Support\Str::limit((string) $notification->message, 497, '...');
        });
    }

    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
        ];
    }

    public function user(): MorphTo
    {
        return $this->morphTo('user', 'user_type', 'user_id');
    }
}
