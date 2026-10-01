<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

/**
 * Does a sanctioned company plausibly match this lead? Conservative (brief 2026-10-01): any candidate means "a
 * person decides"; only a lead without candidates may be marked clear.
 *
 * Screened names: the CRM name, facts.brand_name when present and the domain's registrable label, each
 * normalised (SanctionsNames). A sanctioned name or alias is a candidate when, for any screened name:
 * - exact:  it equals the screened name;
 * - tokens: it contains every distinctive token of the screened name and has at most MAX_EXTRA_TOKENS distinctive
 *           tokens more ("Rosoboronexport Software" → "Rosoboronexport"); a screened name of generic words only
 *           ("Global Systems Group") has no distinctive token and is compared exactly only;
 * - domain: the label equals its tokens joined without spaces, all of them or without generic words
 *           (almazantey.com → "Almaz-Antey").
 */
final class SanctionsMatcher
{
    public const MAX_EXTRA_TOKENS = 2;

    /**
     * @return array{
     *     screened: list<array{kind: string, name: string}>,
     *     candidates: list<array{entity_id: string, name: string, matched_name: string, datasets: list<string>, countries: list<string>, rule: string, screened: string}>
     * }
     */
    public function screen(SanctionsIndex $index, string $crmName, string $brandName, string $domain): array
    {
        $screened = [];
        foreach (['crm' => $crmName, 'brand' => $brandName, 'domain' => SanctionsNames::registrableLabel($domain)] as $kind => $raw) {
            $name = SanctionsNames::normalise($raw);
            if ($name !== '') {
                $screened[] = ['kind' => $kind, 'name' => $name];
            }
        }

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

        $tokens = SanctionsNames::distinctive(SanctionsNames::tokens($name));
        if ($tokens !== []) {
            foreach ($index->containingAll($tokens) as $i) {
                if ($index->distinctiveCount($i) - count($tokens) <= self::MAX_EXTRA_TOKENS) {
                    $found[] = [$i, 'tokens'];
                }
            }
        }

        if ($kind === 'domain') {
            foreach ($index->joined(str_replace(' ', '', $name)) as $i) {
                $found[] = [$i, 'domain'];
            }
        }

        return $found;
    }
}
