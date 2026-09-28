<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Models;

use App\Domains\Advisor\Outreach\Models\Concerns\WritesTimezoneOffset;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One-time authorization code; only its sha256 is stored. */
class OAuthCode extends Model
{
    use HasUuids;
    use WritesTimezoneOffset;

    public const UPDATED_AT = null;

    protected $connection = 'advisor';

    protected $table = 'outreach_oauth_codes';

    protected $fillable = ['code_hash', 'client_id', 'user_id', 'redirect_uri', 'code_challenge', 'scope', 'expires_at', 'used_at'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];
}
