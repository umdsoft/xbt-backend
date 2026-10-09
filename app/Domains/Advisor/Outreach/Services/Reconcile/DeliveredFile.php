<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Reconcile;

use InvalidArgumentException;

/**
 * The Message-IDs of the letters released by hand after the network fix (outreach:reconcile-undelivered): one per
 * line, with or without <>, under a "# delivered" or "# bounced" comment line (delivered until a header says
 * otherwise). Blank lines are skipped. Anything that is not a Message-ID fails the whole file, so a typo never
 * silently turns a delivered letter into an undelivered one.
 */
final class DeliveredFile
{
    /** @return array{delivered: list<string>, bounced: list<string>} lower-case Message-IDs without <> */
    public static function parse(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Delivered file not found or not readable: {$path}");
        }
        $lines = preg_split('/\R/u', (string) file_get_contents($path)) ?: [];

        $out = ['delivered' => [], 'bounced' => []];
        $section = 'delivered';
        foreach ($lines as $number => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                $section = str_contains(strtolower($line), 'bounce') ? 'bounced' : (str_contains(strtolower($line), 'deliver') ? 'delivered' : $section);

                continue;
            }
            $id = strtolower(trim($line, '<> '));
            if (preg_match('/^[^\s<>@]+@[^\s<>@]+$/', $id) !== 1) {
                throw new InvalidArgumentException('Delivered file line '.($number + 1).' is not a Message-ID: '.mb_substr($line, 0, 80));
            }
            $out[$section][] = $id;
        }

        return ['delivered' => array_values(array_unique($out['delivered'])), 'bounced' => array_values(array_unique($out['bounced']))];
    }
}
