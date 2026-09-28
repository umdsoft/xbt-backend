<?php

declare(strict_types=1);

namespace App\Domains\It\Policies;

use App\Domains\It\Support\ItAccess;

/** Site settings: admins only. */
final class SettingPolicy extends ItPolicy
{
    protected ?string $view = ItAccess::SETTINGS_MANAGE;

    protected ?string $create = ItAccess::SETTINGS_MANAGE;

    protected ?string $update = ItAccess::SETTINGS_MANAGE;
}
