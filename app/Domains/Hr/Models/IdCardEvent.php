<?php

declare(strict_types=1);

namespace App\Domains\Hr\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Guvohnoma hodisasi (issued|printed|revoked|reissued). Faqat yoziladi — o'zgarmaydi.
 */
class IdCardEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const ACTION_ISSUED = 'issued';

    public const ACTION_REISSUED = 'reissued';

    public const ACTION_PRINTED = 'printed';

    public const ACTION_REVOKED = 'revoked';

    protected $connection = 'hr';

    protected $table = 'employee_id_card_events';

    protected $fillable = ['card_id', 'action', 'user_id', 'note'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<HrProfile, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(HrProfile::class, 'user_id')->withTrashed();
    }
}
