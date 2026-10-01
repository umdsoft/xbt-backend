<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsIndex;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsMatcher;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsNames;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The matching rules of the automatic sanctions screening (brief 2026-10-01): conservative, a possible match is
 * left for a person. Built on a small CSV in the real targets.simple.csv layout.
 */
class SanctionsMatcherTest extends TestCase
{
    use SanctionsFixtures;

    private SanctionsIndex $index;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSanctionsDir();
        File::ensureDirectoryExists($this->sanctionsDir);
        $csv = $this->sanctionsDir.'/targets.simple.csv';
        file_put_contents($csv, $this->sanctionsCsv($this->sanctionedRows()));
        $this->index = SanctionsIndex::fromCsv($csv, self::VERSION, self::UPDATED_AT);
    }

    protected function tearDown(): void
    {
        $this->dropSanctionsDir();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function candidates(string $name, string $brand = '', string $domain = 'unrelated-lead.test'): array
    {
        return (new SanctionsMatcher)->screen($this->index, $name, $brand, $domain)['candidates'];
    }

    /** @return list<string> */
    private function entityIds(string $name, string $brand = '', string $domain = 'unrelated-lead.test'): array
    {
        return array_values(array_unique(array_column($this->candidates($name, $brand, $domain), 'entity_id')));
    }

    public function test_an_exact_name_is_a_possible_match_with_the_entity_details(): void
    {
        $candidates = $this->candidates('Rosoboronexport');

        $this->assertSame(['NK-roso'], array_values(array_unique(array_column($candidates, 'entity_id'))));
        $first = $candidates[0];
        $this->assertSame('Rosoboronexport', $first['name']);
        $this->assertSame('exact', $first['rule']);
        $this->assertSame(['ru'], $first['countries']);
        $this->assertSame(['US OFAC Specially Designated Nationals (SDN) List', 'EU Sanctions Map'], $first['datasets']);
    }

    public function test_an_alias_matches_and_names_both_the_alias_and_the_entity(): void
    {
        $candidates = $this->candidates('Sigmatek Holding Ltd');

        $this->assertSame(['NK-sigma'], array_values(array_unique(array_column($candidates, 'entity_id'))));
        $this->assertSame('Federal State Unitary Enterprise Sigma Plant', $candidates[0]['name']);
        $this->assertSame('sigmatek holding', $candidates[0]['matched_name']);
        $this->assertSame(['ru', 'by'], $candidates[0]['countries']);
    }

    public function test_all_distinctive_tokens_inside_a_sanctioned_name_are_a_possible_match(): void
    {
        $candidates = $this->candidates('Rosoboronexport Software');

        $this->assertContains('NK-roso', array_column($candidates, 'entity_id'));
        $this->assertSame('tokens', $candidates[0]['rule']);
    }

    public function test_a_sanctioned_name_may_have_at_most_two_more_distinctive_tokens(): void
    {
        // "Nova Petroleum Shipping Refining Company": nova + 3 more distinctive tokens (company is generic).
        $this->assertSame([], $this->entityIds('Nova Labs'));
        $this->assertSame(['NK-nova4'], $this->entityIds('Nova Petroleum Labs'));
    }

    public function test_an_overlap_of_generic_words_only_is_no_match(): void
    {
        $this->assertSame([], $this->entityIds('Global Systems Group'));
    }

    public function test_cyrillic_names_match_after_the_legal_form_is_stripped(): void
    {
        $this->assertSame(['NK-rostec'], $this->entityIds('Ростех'));
        $this->assertSame(['NK-roso'], $this->entityIds('АО «Рособоронэкспорт»'));
    }

    public function test_there_is_no_transliteration_between_scripts(): void
    {
        // Known limitation (report): a Cyrillic CRM name is not compared with a Latin listing.
        $this->assertSame([], $this->entityIds('ООО Ромашка'));
        $this->assertSame(['NK-romashka'], $this->entityIds('Romashka GmbH'));
    }

    public function test_legal_forms_are_stripped_before_the_exact_comparison(): void
    {
        $this->assertSame(['NK-abc'], $this->entityIds('ABC GmbH'));
        $this->assertSame([], $this->entityIds('ABCD Software'));
    }

    public function test_the_brand_name_is_screened_too(): void
    {
        $candidates = $this->candidates('Acme Ltd', 'Rosoboronexport');

        $this->assertSame(['NK-roso'], array_values(array_unique(array_column($candidates, 'entity_id'))));
        $this->assertSame('brand', $candidates[0]['screened']);
    }

    public function test_a_domain_label_equal_to_a_sanctioned_name_joined_is_a_possible_match(): void
    {
        $candidates = $this->candidates('Zeta Apps', '', 'almazantey.com');

        $this->assertSame(['NK-almaz'], array_values(array_unique(array_column($candidates, 'entity_id'))));
        $this->assertSame('domain', $candidates[0]['rule']);
        $this->assertSame([], $this->entityIds('Zeta Apps', '', 'zetaapps.com'));
        // The label is a screened name too: "almaz" is a distinctive token of "Almaz-Antey" (one more token).
        $this->assertSame(['NK-almaz'], $this->entityIds('Zeta Apps', '', 'almaz.com'));
    }

    public function test_persons_and_vessels_are_not_screened_against(): void
    {
        $this->assertSame([], $this->entityIds('Sidorov'));
        $this->assertSame([], $this->entityIds('Ivan Sidorov'));
        $this->assertSame([], $this->entityIds('Abrau'));
    }

    public function test_the_screened_names_are_reported_normalised(): void
    {
        $screened = (new SanctionsMatcher)->screen($this->index, 'Exadel, Inc.', 'Exadel', 'www.exadel.co.uk')['screened'];

        $this->assertSame([['kind' => 'crm', 'name' => 'exadel'], ['kind' => 'brand', 'name' => 'exadel'], ['kind' => 'domain', 'name' => 'exadel']], $screened);
    }

    public function test_the_registrable_label_skips_www_subdomains_and_second_level_suffixes(): void
    {
        $this->assertSame('exadel', SanctionsNames::registrableLabel('exadel.com'));
        $this->assertSame('foo', SanctionsNames::registrableLabel('www.foo.co.uk'));
        $this->assertSame('bar', SanctionsNames::registrableLabel('bar.com.tr'));
        $this->assertSame('baz', SanctionsNames::registrableLabel('app.baz.io'));
        $this->assertSame('', SanctionsNames::registrableLabel(''));
    }

    public function test_normalisation_lowercases_strips_legal_forms_and_keeps_letters_and_digits_of_any_script(): void
    {
        $this->assertSame('forte group', SanctionsNames::normalise('  FORTE-Group, LLC '));
        $this->assertSame('ромашка', SanctionsNames::normalise('ООО "Ромашка"'));
        $this->assertSame('1c bitrix', SanctionsNames::normalise('1C-Bitrix Ltd.'));
        $this->assertSame('华为技术', SanctionsNames::normalise('华为技术'));
    }
}
