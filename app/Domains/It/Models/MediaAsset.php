<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * An image with its licence data (credits page). `disk`:
 *   it_public — CMS upload, `path` relative to storage/app/public/it;
 *   static    — seed image shipped with the frontend, `path` = base file name
 *               served as /img/{path}-{width}.{avif|webp|jpg}.
 *
 * author + license are always required; license_url and source_url may only be
 * empty for licence `client` (material supplied by the client).
 *
 * @property int $id
 * @property string $disk
 * @property string $path
 */
class MediaAsset extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;

    public const DISK_UPLOAD = 'it_public';

    public const DISK_STATIC = 'static';

    public const LICENSE_CLIENT = 'client';

    protected $table = 'media_assets';

    /** @var list<string> */
    protected array $localized = ['alt'];

    /**
     * `disk` is deliberately NOT fillable: CMS uploads always land on the upload
     * disk (default below); only the importer sets `static` for seed images.
     */
    protected $fillable = [
        'key', 'path', 'width', 'height', 'mime', 'size_bytes', 'alt', 'author',
        'license', 'license_url', 'source_url', 'commons_title', 'modifications', 'attribution', 'place', 'focal',
        'status', 'sort',
    ];

    protected $attributes = [
        'disk' => self::DISK_UPLOAD,
    ];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'size_bytes' => 'integer',
        'focal' => 'array',
        'sort' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (MediaAsset $asset): void {
            if (! in_array($asset->disk, [self::DISK_UPLOAD, self::DISK_STATIC], true)) {
                throw new \DomainException("Unknown media disk \"{$asset->disk}\".");
            }
            if ($asset->exists && $asset->isDirty('disk')) {
                throw new \DomainException('The disk of a media asset cannot be changed.');
            }
            $asset->assertLicenceComplete();
            $asset->fillUploadMetadata();
        });
    }

    public function assertLicenceComplete(): void
    {
        $errors = [];
        foreach (['author', 'license'] as $field) {
            if (blank($this->getAttribute($field))) {
                $errors[$field] = "The {$field} field is required.";
            }
        }

        if ($this->license !== self::LICENSE_CLIENT) {
            foreach (['license_url', 'source_url'] as $field) {
                if (blank($this->getAttribute($field))) {
                    $errors[$field] = "The {$field} field is required unless the licence is \"client\".";
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Store width/height/mime/size of an uploaded file (CMS uploads only). */
    private function fillUploadMetadata(): void
    {
        if ($this->disk !== self::DISK_UPLOAD || blank($this->path) || ! $this->isDirty('path')) {
            return;
        }

        $disk = Storage::disk(self::DISK_UPLOAD);
        if (! $disk->exists($this->path)) {
            return;
        }

        $absolute = $disk->path($this->path);
        $info = @getimagesize($absolute);
        if (is_array($info)) {
            $this->width = (int) $info[0];
            $this->height = (int) $info[1];
            $this->mime = (string) ($info['mime'] ?? $this->mime);
        }
        $this->size_bytes = (int) $disk->size($this->path);
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        // Media appear in credits, catalogues (logos/covers) and pages.
        return ['*'];
    }
}
