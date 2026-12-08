<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A "help me sign in" message sent from the portal login page. */
class SupportRequest extends Model
{
    /** Topic key => what the sender sees. */
    public const TOPICS = [
        'cannot_sign_in' => 'I cannot sign in',
        'password' => 'I forgot my password',
        'account_status' => 'My partner account is still pending',
        'other' => 'Something else',
    ];

    protected $fillable = ['name', 'email', 'business_name', 'topic', 'message', 'status', 'resolved_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function topicLabel(): string
    {
        return self::TOPICS[$this->topic] ?? 'Something else';
    }
}
