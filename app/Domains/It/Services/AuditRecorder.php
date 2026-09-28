<?php

declare(strict_types=1);

namespace App\Domains\It\Services;

use App\Domains\It\Models\AuditEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Append-only audit trail for every `it` model write (it.audit_log is
 * protected by a trigger: no UPDATE / DELETE / TRUNCATE).
 *
 * Actor: the CMS admin (guard it_admin), otherwise the default guard, otherwise
 * null (public API / console / queue).
 */
final class AuditRecorder
{
    private const IGNORED = ['created_at', 'updated_at'];

    private const REDACTED = '[redacted]';

    public function created(Model $model): void
    {
        $this->write($model, 'created', $this->snapshot($model));
    }

    public function updated(Model $model): void
    {
        $changes = [];
        foreach (array_keys($model->getChanges()) as $key) {
            if (in_array($key, self::IGNORED, true)) {
                continue;
            }
            $changes[$key] = $this->redacted($model, $key)
                ? self::REDACTED
                : ['old' => $model->getOriginal($key), 'new' => $model->getAttribute($key)];
        }

        if ($changes === []) {
            return;
        }

        $this->write($model, 'updated', $changes);
    }

    public function deleted(Model $model): void
    {
        $this->write($model, 'deleted', $this->snapshot($model));
    }

    /** @return array<string, mixed> */
    private function snapshot(Model $model): array
    {
        $out = [];
        foreach ($model->attributesToArray() as $key => $value) {
            if (in_array($key, self::IGNORED, true)) {
                continue;
            }
            $out[$key] = $this->redacted($model, $key) ? self::REDACTED : $value;
        }

        return $out;
    }

    private function redacted(Model $model, string $key): bool
    {
        return method_exists($model, 'auditRedactedAttributes')
            && in_array($key, $model->auditRedactedAttributes(), true);
    }

    /** @param  array<string, mixed>  $changes */
    private function write(Model $model, string $action, array $changes): void
    {
        $user = $this->actor();

        AuditEntry::query()->create([
            'user_id' => $user?->getKey(),
            'user_login' => $user?->login,
            'action' => $action,
            'auditable_type' => class_basename($model),
            'auditable_id' => (string) $model->getKey(),
            'changes' => $changes,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    private function actor(): ?User
    {
        foreach (['it_admin', null] as $guard) {
            try {
                $user = Auth::guard($guard)->user();
            } catch (\Throwable) {
                continue;
            }
            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }
}
