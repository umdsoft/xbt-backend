<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\PublishesContent;

/**
 * Site settings as key/value (jsonb). Keys in KEYS; the public `site`
 * endpoint reads them.
 *
 * @property string $key
 * @property mixed $value
 */
class Setting extends ItModel
{
    use PublishesContent;

    public const CONTACT_EMAIL = 'contact_email';

    public const CONTACT_PHONE = 'contact_phone';

    /** Translatable `{en, ru, uz}`. */
    public const CONTACT_ADDRESS = 'contact_address';

    public const SHOW_PDF_DOWNLOADS = 'show_pdf_downloads';

    /** list of `{network, url}`. */
    public const SOCIAL = 'social';

    public const KEYS = [
        self::CONTACT_EMAIL, self::CONTACT_PHONE, self::CONTACT_ADDRESS,
        self::SHOW_PDF_DOWNLOADS, self::SOCIAL,
    ];

    public const SOCIAL_NETWORKS = ['linkedin', 'telegram', 'facebook', 'instagram', 'x', 'youtube'];

    protected $table = 'settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'json'];

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::query()->find($key);

        return $row === null || $row->value === null ? $default : $row->value;
    }

    public static function put(string $key, mixed $value): void
    {
        $row = static::query()->findOrNew($key);
        $row->key = $key;
        $row->value = $value;
        $row->save();
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['site'];
    }
}
