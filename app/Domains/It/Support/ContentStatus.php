<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Publication status shared by every content table. Only `published` rows are
 * ever returned by the public API; `unverified` marks facts (or content built
 * on them) whose source has not been confirmed.
 */
final class ContentStatus
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const UNVERIFIED = 'unverified';

    /** @var list<string> */
    public const ALL = [self::DRAFT, self::PUBLISHED, self::UNVERIFIED];

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::DRAFT => 'Draft',
            self::PUBLISHED => 'Published',
            self::UNVERIFIED => 'Unverified',
        ];
    }

    public static function color(?string $status): string
    {
        return match ($status) {
            self::PUBLISHED => 'success',
            self::UNVERIFIED => 'danger',
            default => 'gray',
        };
    }
}
