<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class MobileAccessToken extends Model
{
    protected $fillable = [
        'user_id',
        'tenant_id',
        'device_name',
        'device_platform',
        'fcm_token',
        'token_hash',
        'last_used_at',
        'expires_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Issue a new cryptographically secure Bearer token for a mobile device.
     *
     * @return array{token: MobileAccessToken, plain_text_token: string}
     */
    public static function issue(
        User $user,
        int $tenantId,
        string $deviceName = 'Giggs Mobile App',
        string $platform = 'android',
        ?string $fcmToken = null,
        int $ttlDays = 30
    ): array {
        $plain = 'giggs_mob_' . Str::random(48);
        $token = self::create([
            'user_id' => $user->id,
            'tenant_id' => $tenantId,
            'device_name' => $deviceName,
            'device_platform' => $platform,
            'fcm_token' => $fcmToken,
            'token_hash' => hash('sha256', $plain),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($ttlDays),
        ]);

        return [
            'token' => $token,
            'plain_text_token' => $plain,
        ];
    }

    public function isValid(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }
        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }
        return true;
    }
}
