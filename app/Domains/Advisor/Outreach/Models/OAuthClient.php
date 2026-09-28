<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Models;

use App\Domains\Advisor\Outreach\Models\Concerns\WritesTimezoneOffset;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A dynamically registered public OAuth client (e.g. claude.ai). PKCE only, no secret. */
class OAuthClient extends Model
{
    use HasUuids;
    use WritesTimezoneOffset;

    protected $connection = 'advisor';

    protected $table = 'outreach_oauth_clients';

    protected $fillable = ['client_id', 'client_name', 'redirect_uris', 'last_used_at', 'revoked_at'];

    protected $casts = [
        'redirect_uris' => 'array',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function allowsRedirect(string $uri): bool
    {
        return $this->revoked_at === null && in_array($uri, (array) $this->redirect_uris, true);
    }
}
