<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Auth\Casts\UtcTimestamp;
use Modules\Core\Models\CoreModel;

final class AuthPlatformSessionModel extends CoreModel
{
    protected $table = 'auth_platform_sessions';

    public function accessTokens(): HasMany
    {
        return $this->hasMany(AuthPlatformAccessTokenModel::class, 'platform_session_id');
    }

    protected $fillable = [
        'public_id', 'platform_operator_id', 'status', 'ip_address', 'user_agent',
        'device_name', 'authenticated_at', 'last_activity_at',
        'expires_at', 'revoked_at', 'revocation_reason', 'row_version',
    ];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'platform_operator_id' => 'integer', 'authenticated_at' => UtcTimestamp::class,
            'last_activity_at' => UtcTimestamp::class,
            'expires_at' => UtcTimestamp::class, 'revoked_at' => UtcTimestamp::class,
        ]);
    }
}
