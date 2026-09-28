<?php

declare(strict_types=1);

namespace App\Domains\It\Policies;

use App\Domains\It\Support\ItAccess;

/** The audit log is read-only and admin-only. */
final class AuditEntryPolicy extends ItPolicy
{
    protected ?string $view = ItAccess::AUDIT_VIEW;
}
