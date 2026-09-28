<?php

declare(strict_types=1);

namespace App\Domains\It\Models\Concerns;

use App\Domains\It\Services\AuditRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes an `it.audit_log` row (who / when / what changed) for every create,
 * update and delete of the using model.
 *
 * `protected array $auditRedact` lists attributes whose values must never be
 * copied into the log (PII, secrets): only the fact that they changed is kept.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(static fn (Model $model) => app(AuditRecorder::class)->created($model));
        static::updated(static fn (Model $model) => app(AuditRecorder::class)->updated($model));
        static::deleted(static fn (Model $model) => app(AuditRecorder::class)->deleted($model));
    }

    /** @return list<string> */
    public function auditRedactedAttributes(): array
    {
        return $this->auditRedact ?? [];
    }
}
