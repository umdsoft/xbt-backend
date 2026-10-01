<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

/**
 * Does a sanctioned company plausibly match this lead? Conservative (brief 2026-10-01, review fix round 1): any
 * candidate means "a person decides"; only a lead without candidates may be marked clear.
 *
 * Screened names: the CRM name, facts.brand_name when present and the domain's registrable label, each
 * normalised (SanctionsNames). A sanctioned name or alias is a candidate when, for any screened name:
 * - exact:     it equals the screened name;
 * - tokens:    it contains every distinctive token of the screened name and has at most MAX_EXTRA_TOKENS distinctive
 *              tokens more ("Rosoboronexport Software" → "Rosoboronexport");
 * - contained: every one of its distinctive tokens (at least one) is in the screened name, and the screened name
 *              has at most MAX_EXTRA_TOKENS distinctive tokens more ("Hikvision Europe" → "Hikvision");
 * - joined:    its tokens joined without spaces (all of them, or without generic words) equal the screened name's
 *              joined the same way ("VTB Software" → "VTB", "KasperskyLab" → "Kaspersky Lab", "Rosoboron Export");
 *              for the domain label the rule is named `domain` (almazantey.com → "Almaz-Antey").
 * A screened name of generic words only ("Global Systems Group") has no distinctive token and no specific join: it
 * is compared exactly and as a whole join only.
 */
final class SanctionsMatcher
{
    public const MAX_EXTRA_TOKENS = 2;

    /**
     * The normalised names screened for a lead, in order crm, brand, domain (empty ones left out).
     *
     * @return list<array{kind: string, name: string}>
     */
    public static function screenedNames(string $crmName, string $brandName, string $domain): array
    {
        $screened = [];
        foreach (['crm' => $crmName, 'brand' => $brandName, 'domain' => SanctionsNames::registrableLabel($domain)] as $kind => $raw) {
            $name = SanctionsNames::normalise($raw);
            if ($name !== '') {
                $screened[] = ['kind' => $kind, 'name' => $name];
            }
        }

        return $screened;
    }

    /**
     * @return array{
     *     screened: list<array{kind: string, name: string}>,
     *     candidates: list<array{entity_id: string, name: string, matched_name: string, datasets: list<string>, countries: list<string>, rule: string, screened: string}>
     * }
     */
    public function screen(SanctionsIndex $index, string $crmName, string $brandName, string $domain): array
    {
        $screened = self::screenedNames($crmName, $brandName, $domain);

        $candidates = []; // entity id => the first rule that found it
        foreach ($screened as $one) {
            foreach ($this->matches($index, $one['kind'], $one['name']) as [$name, $rule]) {
                $entity = $index->describe($name);
                $candidates[$entity['entity_id']] ??= $entity + ['rule' => $rule, 'screened' => $one['kind']];
            }
        }

        return ['screened' => $screened, 'candidates' => array_values($candidates)];
    }

    /** @return list<array{0: int, 1: string}> name index and rule */
    private function matches(SanctionsIndex $index, string $kind, string $name): array
    {
        $found = array_map(static fn (int $i): array => [$i, 'exact'], $index->exact($name));

        $all = SanctionsNames::tokens($name);
        $tokens = SanctionsNames::distinctive($all);
        if ($tokens !== []) {
            foreach ($index->containingAll($tokens) as $i) {
                if ($index->distinctiveCount($i) - count($tokens) <= self::MAX_EXTRA_TOKENS) {
                    $found[] = [$i, 'tokens'];
                }
            }
            foreach ($index->containedIn($tokens) as $i => $count) {
                if (count($tokens) - $count <= self::MAX_EXTRA_TOKENS) {
                    $found[] = [$i, 'contained'];
                }
            }
        }

        $joinedRule = $kind === 'domain' ? 'domain' : 'joined';
        foreach (array_unique(array_filter([implode('', $all), SanctionsNames::specificJoin($all)])) as $key) {
            foreach ($index->joined((string) $key) as $i) {
                $found[] = [$i, $joinedRule];
            }
        }

        return $found;
    }
}
