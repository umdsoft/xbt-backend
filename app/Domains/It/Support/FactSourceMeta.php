<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Derives a fact's human source title and link from its `source` text, using
 * the list shared with the frontend snapshot (`content/sources.yaml`: first
 * case-insensitive `match` wins). Keeps API and snapshot source notes identical.
 */
final class FactSourceMeta
{
    /** @param list<array{match: string, title: string}> $rules */
    private function __construct(private readonly array $rules) {}

    /** @param mixed $rows parsed content/sources.yaml */
    public static function fromRows(mixed $rows): self
    {
        $rules = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $match = is_array($row) ? ($row['match'] ?? null) : null;
            $title = is_array($row) ? ($row['title'] ?? null) : null;
            if (is_string($match) && $match !== '' && is_string($title) && $title !== ''
                && @preg_match(self::pattern($match), '') !== false) {
                $rules[] = ['match' => $match, 'title' => $title];
            }
        }

        return new self($rules);
    }

    public static function none(): self
    {
        return new self([]);
    }

    public function title(?string $source): ?string
    {
        if ($source === null || $source === '') {
            return null;
        }
        foreach ($this->rules as $rule) {
            if (preg_match(self::pattern($rule['match']), $source) === 1) {
                return $rule['title'];
            }
        }

        return null;
    }

    /** First http(s) URL inside the source text (same rule as the snapshot builder). */
    public static function url(?string $source): ?string
    {
        if ($source !== null && preg_match('~https?://[^\s;,)]+~i', $source, $m) === 1) {
            return $m[0];
        }

        return null;
    }

    private static function pattern(string $match): string
    {
        return '~'.str_replace('~', '\~', $match).'~i';
    }
}
