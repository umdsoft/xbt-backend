<?php

declare(strict_types=1);

namespace App\Domains\It\Policies;

use App\Domains\It\Support\ItAccess;

/** Pages, sections, facts, catalogues, FAQ, media: viewers read, editors/admins write. */
final class ContentPolicy extends ItPolicy
{
    protected ?string $view = ItAccess::CONTENT_VIEW;

    protected ?string $create = ItAccess::CONTENT_MANAGE;

    protected ?string $update = ItAccess::CONTENT_MANAGE;

    protected ?string $delete = ItAccess::CONTENT_DELETE;
}
