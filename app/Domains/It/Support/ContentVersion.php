<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Version token of the public content. Public API cache keys embed it, so a
 * bump (any CMS write) makes every cached payload unreachable at once — no
 * per-key invalidation needed. A random token (not a counter) survives a
 * cache flush without ever reusing an old key.
 */
final class ContentVersion
{
    public const KEY = 'it:content:version';

    public function current(): string
    {
        return (string) Cache::rememberForever(self::KEY, static fn (): string => Str::random(16));
    }

    public function bump(): void
    {
        Cache::forever(self::KEY, Str::random(16));
    }
}
