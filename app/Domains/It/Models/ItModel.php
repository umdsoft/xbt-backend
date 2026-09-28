<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\Auditable;
use App\Domains\It\Support\ContentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Base of every `it` schema model: connection + audit trail + status scope.
 */
abstract class ItModel extends Model
{
    use Auditable;

    protected $connection = 'it';

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), ContentStatus::PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->getAttribute('status') === ContentStatus::PUBLISHED;
    }
}
