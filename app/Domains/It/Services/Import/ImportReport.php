<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Import;

/** Counts of one import part (facts, pages, sections, faq, images). */
final class ImportReport
{
    public int $created = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $skipped = 0;

    /** @var list<string> */
    public array $warnings = [];

    public function __construct(public readonly string $name) {}

    public function record(string $outcome): void
    {
        match ($outcome) {
            'created' => $this->created++,
            'updated' => $this->updated++,
            'unchanged' => $this->unchanged++,
            default => $this->skipped++,
        };
    }

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function changed(): bool
    {
        return $this->created + $this->updated > 0;
    }

    /** @return array{name: string, created: int, updated: int, unchanged: int, skipped: int} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'created' => $this->created,
            'updated' => $this->updated,
            'unchanged' => $this->unchanged,
            'skipped' => $this->skipped,
        ];
    }
}
