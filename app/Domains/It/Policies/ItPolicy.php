<?php

declare(strict_types=1);

namespace App\Domains\It\Policies;

use App\Domains\It\Support\ItAccess;
use App\Models\User;

/**
 * Filament ability -> ItAccess permission. Subclasses set the permissions;
 * `null` denies the ability for every role. Soft-delete abilities are always
 * denied (no it model is soft-deletable).
 */
abstract class ItPolicy
{
    protected ?string $view = null;

    protected ?string $create = null;

    protected ?string $update = null;

    protected ?string $delete = null;

    public function __construct(protected readonly ItAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->allows($user, $this->view);
    }

    public function view(User $user, mixed $record = null): bool
    {
        return $this->allows($user, $this->view);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, $this->create);
    }

    public function update(User $user, mixed $record = null): bool
    {
        return $this->allows($user, $this->update);
    }

    public function replicate(User $user, mixed $record = null): bool
    {
        return $this->allows($user, $this->create);
    }

    public function reorder(User $user): bool
    {
        return $this->allows($user, $this->update);
    }

    public function delete(User $user, mixed $record = null): bool
    {
        return $this->allows($user, $this->delete);
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, $this->delete);
    }

    public function forceDelete(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    protected function allows(User $user, ?string $permission): bool
    {
        return $permission !== null && $this->access->can($user, $permission);
    }
}
