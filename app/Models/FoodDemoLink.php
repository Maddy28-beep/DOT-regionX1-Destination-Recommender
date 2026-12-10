<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * A temporary, revocable link that switches the food-restrictions demonstration dataset on for whoever opens it, with no account and no
 * administrative rights (see App\Http\Middleware\FoodDemoSession). Nothing here touches a restaurant record.
 */
class FoodDemoLink extends Model
{
    public const UPDATED_AT = null;

    /** The expiry choices offered to the administrator, in minutes. The longest is also the hard cap. */
    public const DURATIONS = [60 => '1 hour', 240 => '4 hours', 1440 => '24 hours', 4320 => '3 days', 10080 => '7 days'];
    public const DEFAULT_MINUTES = 1440;

    protected $guarded = [];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime', 'created_at' => 'datetime'];

    /** Creates a link and returns it; the secret is read back with url(). */
    public static function issue(int $minutes, ?string $label, ?string $adminId): self
    {
        $minutes = max(5, min($minutes, max(array_keys(self::DURATIONS))));
        $secret = Str::random(48);

        return self::create([
            'token_hash' => self::hash($secret),
            'token_encrypted' => Crypt::encryptString($secret),
            'label' => $label !== null && trim($label) !== '' ? Str::limit(trim($label), 80, '') : null,
            'created_by' => $adminId,
            'expires_at' => now()->addMinutes($minutes),
        ]);
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** The link a visitor opens, or null if the secret cannot be read (for instance after the application key changed). */
    public function url(): ?string
    {
        try {
            return route('food-demo.enter', ['token' => Crypt::decryptString($this->token_encrypted)]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function isActive(?Carbon $at = null): bool
    {
        $at ??= now();

        return $this->revoked_at === null && $this->expires_at->gt($at);
    }

    public function status(): string
    {
        return $this->revoked_at !== null ? 'revoked' : ($this->expires_at->isPast() ? 'expired' : 'active');
    }

    /** The link whose secret this is, active or not; null when there is no such link. */
    public static function findBySecret(string $secret): ?self
    {
        return self::where('token_hash', self::hash($secret))->first();
    }

    public function revoke(): void
    {
        if ($this->revoked_at === null) {
            $this->forceFill(['revoked_at' => now()])->save();
        }
    }
}
