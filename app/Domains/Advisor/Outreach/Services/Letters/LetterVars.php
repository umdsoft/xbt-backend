<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Letters;

/** The per-company values of one letter series (spec 2026-09-29 §6.1). */
final class LetterVars
{
    public function __construct(
        public readonly string $company,
        public readonly ?string $person,
        public readonly string $industry,
        public readonly string $hook,
    ) {}
}
