<?php

declare(strict_types=1);

namespace App\Domains\It\Policies;

use App\Domains\It\Support\ItAccess;
use App\Models\User;

/**
 * Incoming requests hold PII: editors/admins only (viewers get nothing).
 * Leads are created by the public form, never in the CMS; deletion (e.g. an
 * erasure request) is an admin act.
 */
final class LeadPolicy extends ItPolicy
{
    protected ?string $view = ItAccess::LEADS_VIEW;

    protected ?string $create = null;

    protected ?string $update = ItAccess::LEADS_MANAGE;

    protected ?string $delete = ItAccess::SETTINGS_MANAGE;

    public function forward(User $user, mixed $record = null): bool
    {
        return $this->allows($user, ItAccess::LEADS_FORWARD);
    }
}
