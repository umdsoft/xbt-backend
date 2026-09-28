<?php

declare(strict_types=1);

namespace App\Domains\It\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Demo catalogue rows (slug prefix `demo_`, ItDemoCatalogueSeeder) must never
 * exist in production — refused at the model level, whoever writes them.
 */
trait RefusesDemoRowsInProduction
{
    public const DEMO_PREFIX = 'demo_';

    public static function bootRefusesDemoRowsInProduction(): void
    {
        static::saving(static function (Model $model): void {
            if (! app()->environment('production')) {
                return;
            }

            if (str_starts_with((string) $model->getAttribute('slug'), self::DEMO_PREFIX)) {
                throw new RuntimeException('Demo catalogue rows (slug "'.self::DEMO_PREFIX.'*") are not allowed in production.');
            }
        });
    }
}
