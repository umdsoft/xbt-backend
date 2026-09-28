<?php

declare(strict_types=1);

namespace App\Domains\It\Models\Concerns;

use App\Domains\It\Services\ContentChangeNotifier;
use App\Domains\It\Support\ContentStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Public content: every write bumps the public API cache version and, when the
 * change can be visible on the site (the record is or was published), queues
 * a frontend revalidation for the model's tags.
 *
 * The using model implements `revalidationTags(): list<string>`
 * (`['*']` = revalidate everything).
 */
trait PublishesContent
{
    public static function bootPublishesContent(): void
    {
        static::saved(static fn (Model $model) => app(ContentChangeNotifier::class)->changed($model));
        static::deleted(static fn (Model $model) => app(ContentChangeNotifier::class)->changed($model));
    }

    /**
     * Could this write change what the public site shows? In the `saved`
     * event getOriginal() still holds the pre-save values (Eloquent syncs the
     * original after firing `saved`), so publish and unpublish both count.
     */
    public function affectsPublicSite(): bool
    {
        if (! array_key_exists('status', $this->getAttributes())) {
            return true;
        }

        return $this->getAttribute('status') === ContentStatus::PUBLISHED
            || $this->getOriginal('status') === ContentStatus::PUBLISHED;
    }
}
