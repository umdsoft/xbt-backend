<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\HookRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Spec 2026-09-29 §6.4: the AI sentence is accepted only when every rule holds. */
class HookRulesTest extends TestCase
{
    private const FACTS = 'Dream Games develops mobile games Royal Match and Royal Kingdom. Offices in Istanbul and London. BelHard has 30 years of experience and over 2000 projects in 50 countries.';

    /** @return iterable<string, array{string, string, string}> */
    public static function goodHooks(): iterable
    {
        yield 'en' => ['en', 'Dream Games', 'Dream Games develops mobile games for iOS and Android, including Royal Match and Royal Kingdom, from its offices in Istanbul and London.'];
        yield 'tr' => ['tr', 'Dream Games', 'Dream Games, İstanbul ve Londra\'daki ofislerinden iOS ve Android platformları için Royal Match ve Royal Kingdom gibi oyunlar geliştirmektedir.'];
        yield 'ru' => ['ru', 'БелХард Девелопмент', 'Компания БелХард Девелопмент разрабатывает программное обеспечение на заказ и решения для бизнеса, имеет 30 лет опыта и более 2 000 проектов в 50 странах.'];
        yield 'az' => ['az', 'ONE Studio', 'ONE Studio Bakıdakı baş ofisindən rəqəmsal məhsullar və brend kommunikasiyası üçün veb-inkişaf, brendləşdirmə və dizayn xidmətləri təqdim edir.'];
        yield 'de' => ['de', 'mgm technology partners', 'mgm technology partners entwickelt modellgetriebene Unternehmenssoftware mit der Low-Code-Plattform A12 und berät Kunden aus Versicherung und öffentlichem Sektor.'];
        yield 'zh' => ['zh', 'FunPlus', 'FunPlus 开发和发行多款移动游戏，产品覆盖 iOS 和 Android 平台，并在全球拥有大量玩家。'];
    }

    #[DataProvider('goodHooks')]
    public function test_good_hooks_pass(string $lang, string $company, string $hook): void
    {
        $this->assertSame([], HookRules::problems($hook, $lang, $company, self::FACTS.' A12'));
    }

    public function test_each_rule_rejects_its_case(): void
    {
        $ok = 'Dream Games develops mobile games for iOS and Android, including Royal Match and Royal Kingdom, from its offices in Istanbul and London.';
        $this->assertContains('length:4', HookRules::problems('Dream Games builds games.', 'en', 'Dream Games', self::FACTS));
        $this->assertContains('company_name_missing', HookRules::problems(str_replace('Dream Games', 'The studio', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('number_not_in_facts:36', HookRules::problems(str_replace('mobile games', '36 mobile games', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:place', HookRules::problems(str_replace('London', 'Uzbekistan', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:praise', HookRules::problems(str_replace('develops', 'is a leading studio that develops', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:url', HookRules::problems($ok.' See https://dreamgames.com.', 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:email', HookRules::problems(str_replace('London.', 'London, jobs@dreamgames.com.', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:offer', HookRules::problems(str_replace('London', 'IT Park', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('no_final_stop', HookRules::problems(rtrim($ok, '.'), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('empty_or_multiline', HookRules::problems("Dream Games develops games.\nMore.", 'en', 'Dream Games', self::FACTS));
        $this->assertContains('wrong_language', HookRules::problems($ok, 'ru', 'Dream Games', self::FACTS));
        $this->assertContains('wrong_language', HookRules::problems($ok, 'az', 'Dream Games', self::FACTS));
    }

    public function test_word_boundaries_and_grouped_numbers_do_not_false_positive(): void
    {
        $facts = 'RideCo connects taxi drivers with riders; 1 000 000 downloads; visit park attractions.';
        $hooks = [
            'RideCo connects taxi drivers with riders across the city and helps them plan routes, payments and ratings in one mobile app.',
            'RideCo lets families visit park attractions and book guided tours in several cities through one simple mobile application.',
            'RideCo has passed 1 000 000 downloads of its mobile app for booking taxi rides and paying drivers without cash.',
        ];

        foreach ($hooks as $hook) {
            $problems = HookRules::problems($hook, 'en', 'RideCo', $facts);
            $this->assertNotContains('banned:tax', $problems);
            $this->assertNotContains('banned:offer', $problems);
            $this->assertNotContains('banned:phone', $problems);
        }
    }

    public function test_real_tax_offer_and_phone_mentions_are_still_banned(): void
    {
        $ok = 'Dream Games develops mobile games for iOS and Android, including Royal Match and Royal Kingdom, from its offices in Istanbul and London.';

        $this->assertContains('banned:tax', HookRules::problems(str_replace('develops', 'pays no taxes and develops', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:offer', HookRules::problems(str_replace('London', 'IT-Park', $ok), 'en', 'Dream Games', self::FACTS));
        $this->assertContains('banned:phone', HookRules::problems($ok.' Call +90 212 555 12 34.', 'en', 'Dream Games', self::FACTS));
    }

    public function test_the_company_name_does_not_decide_the_script(): void
    {
        // A Latin brand inside a Russian sentence, or a Cyrillic legal name inside an English sentence, must not
        // decide the language; the rest of the sentence does (mirrors ai-node tests/test_outreach.py).
        $ruWithLatinBrand = 'Компания Forte Group разрабатывает и сопровождает корпоративное программное обеспечение для крупных заказчиков в Европе и США.';
        $this->assertSame([], HookRules::problems($ruWithLatinBrand, 'ru', 'Forte Group', ''));

        $enWithCyrillicName = 'ФордэКонсалтинг provides custom software development, IT consulting and staff augmentation services to enterprise clients in Europe.';
        $this->assertSame([], HookRules::problems($enWithCyrillicName, 'en', 'ФордэКонсалтинг', ''));
        $this->assertContains('wrong_language', HookRules::problems($enWithCyrillicName, 'en', 'Forte Group', ''));

        $englishWithCyrillicName = 'ТРЭВЕЛ ЛАЙН СИСТЕМС provides booking engines and channel managers for hotels and hostels in many countries of the world.';
        $this->assertContains('wrong_language', HookRules::problems($englishWithCyrillicName, 'ru', 'ТРЭВЕЛ ЛАЙН СИСТЕМС', ''));
        $this->assertContains('wrong_language', HookRules::problems($englishWithCyrillicName, 'ru', 'тРЭВЕЛ   лайн системс', ''));
    }

    public function test_turkish_capitals_are_lowercased_the_same_way_as_on_the_node(): void
    {
        // Mirrors ai-node tests/test_outreach.py: both sides lowercase one-to-one (İ -> i) before the name is
        // stripped, so PCRE and Python's re agree. The only Turkish letter is the İ of the name: the rest is English.
        $sentence = 'BİLGEADAM provides software engineering and technology services to banks and insurers through consulting teams.';
        $this->assertContains('wrong_language', HookRules::problems($sentence, 'tr', 'BilgeAdam', ''));
        $this->assertContains('wrong_language', HookRules::problems(str_replace('BİLGEADAM', 'BILGEADAM', $sentence), 'tr', 'BilgeAdam', ''));
        // A dotless ı is another letter, not a case variant: that word is not the name, and its ı counts as Turkish.
        $this->assertNotContains('wrong_language', HookRules::problems(str_replace('BİLGEADAM', 'Bılgeadam', $sentence), 'tr', 'BilgeAdam', ''));
    }

    public function test_the_name_is_stripped_only_as_a_whole_word(): void
    {
        // A 2-letter name must not be cut out of other words: here that would hide the Azerbaijani word "Əsas".
        $sentence = 'ƏS builds billing software for utilities and telecom operators and runs the Əsas payments platform for small firms.';
        $this->assertContains('wrong_language', HookRules::problems($sentence, 'en', 'ƏS', ''));
        $this->assertSame([], HookRules::problems(str_replace('the Əsas payments', 'a payments', $sentence), 'en', 'ƏS', ''));
        // Punctuation is a word boundary: a Cyrillic name in «guillemets» is still the name.
        $ru = 'Компания «Точные решения» разрабатывает веб- и мобильные приложения на заказ для клиентов из разных отраслей.';
        $this->assertSame([], HookRules::problems($ru, 'ru', 'Точные решения', ''));
    }

    public function test_banned_words_are_a_public_rule_next_to_contact_details(): void
    {
        foreach (['Uzbek Soft Leaders', 'Leading Edge Systems', 'IT Park Partners', 'Tax Advisors Group', 'Innovative Labs'] as $name) {
            $this->assertTrue(HookRules::hasBannedWords($name), $name);
            $this->assertFalse(HookRules::hasContactDetails($name), $name);
        }
        $this->assertFalse(HookRules::hasBannedWords('Forte Group'));
        $this->assertFalse(HookRules::hasBannedWords('sales@forte.test'));
        $this->assertTrue(HookRules::hasContactDetails('sales@forte.test'));
    }

    public function test_zh_length_limit_is_110_characters(): void
    {
        $zh = static function (int $length): string {
            $prefix = 'FunPlus 开发和发行多款移动游戏';

            return $prefix.str_repeat('游', $length - mb_strlen($prefix) - 1).'。';
        };

        $this->assertSame(110, HookRules::MAX_ZH_CHARS);
        $this->assertSame([], HookRules::problems($zh(105), 'zh', 'FunPlus', ''));
        $this->assertSame([], HookRules::problems($zh(110), 'zh', 'FunPlus', ''));
        $this->assertContains('length:115', HookRules::problems($zh(115), 'zh', 'FunPlus', ''));
    }

    public function test_a_fullwidth_number_not_in_the_facts_is_caught(): void
    {
        // Python's \d on the node matches every Unicode digit; the server must too, or it trusts the node after all.
        $hook = 'FunPlus成立于２０１０年，开发和发行多款移动游戏，产品覆盖iOS和Android平台，并在全球拥有大量玩家。';

        $this->assertContains('number_not_in_facts:２０１０', HookRules::problems($hook, 'zh', 'FunPlus', 'FunPlus develops mobile games.'));
        $this->assertNotContains('number_not_in_facts:２０１０', HookRules::problems($hook, 'zh', 'FunPlus', 'FunPlus was founded in ２０１０.'));
    }

    public function test_empty_company_is_a_problem(): void
    {
        $ok = 'Dream Games develops mobile games for iOS and Android, including Royal Match and Royal Kingdom, from its offices in Istanbul and London.';

        $problems = HookRules::problems($ok, 'en', '   ', self::FACTS);

        $this->assertContains('company_empty', $problems);
        $this->assertNotContains('company_name_missing', $problems);
    }
}
