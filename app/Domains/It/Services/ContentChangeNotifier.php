<?php

declare(strict_types=1);

namespace App\Domains\It\Services;

use App\Domains\It\Support\ContentVersion;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Called by PublishesContent on every write of a public model.
 *
 * The cache version is bumped after the surrounding transaction commits (and
 * immediately when there is none): bumping earlier would let a concurrent
 * reader cache the not-yet-committed old state under the new version.
 *
 * Bulk writers (the seed importer) run inside `quietly()` and announce one
 * change at the end instead of one per row.
 */
final class ContentChangeNotifier
{
    private int $muted = 0;

    public function __construct(
        private readonly ContentVersion $version,
        private readonly FrontendRevalidator $revalidator,
    ) {}

    public function changed(Model $model): void
    {
        if ($this->muted > 0) {
            return;
        }

        DB::connection($model->getConnectionName())->afterCommit(fn () => $this->version->bump());

        if (method_exists($model, 'affectsPublicSite') && ! $model->affectsPublicSite()) {
            return;
        }

        $tags = method_exists($model, 'revalidationTags') ? $model->revalidationTags() : ['*'];

        $this->revalidator->queue($tags);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function quietly(Closure $callback): mixed
    {
        $this->muted++;

        try {
            return $callback();
        } finally {
            $this->muted--;
        }
    }

    /** One announcement for a bulk change: bump + revalidate everything. */
    public function changedEverything(): void
    {
        $this->version->bump();
        $this->revalidator->queue(['*']);
    }
}
