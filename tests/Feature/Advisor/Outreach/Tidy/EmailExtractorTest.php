<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Services\Tidy\EmailExtractor;
use App\Domains\Advisor\Outreach\Services\Tidy\SiteEmail;
use Tests\TestCase;

/** Brief 2026-09-30 §2: which address of a company's own site the CRM may record. */
class EmailExtractorTest extends TestCase
{
    private const HOME = 'https://acme.test/';

    /** @return array<int, string> the addresses found in one home page, best first */
    private function emails(string $html, string $domain = 'acme.test'): array
    {
        return array_map(
            static fn (SiteEmail $e): string => $e->email,
            (new EmailExtractor)->fromPages([['url' => self::HOME, 'html' => $html]], $domain),
        );
    }

    public function test_a_mailto_link_loses_its_query_and_is_url_decoded(): void
    {
        $this->assertSame(
            ['info@acme.test'],
            $this->emails('<a href="mailto:%69nfo@acme.test?subject=Hello&amp;body=Hi">Write to us</a>'),
        );
    }

    public function test_a_mailto_link_with_several_addresses_gives_each(): void
    {
        $this->assertSame(['sales@acme.test', 'info@acme.test'], $this->emails('<a href="mailto:info@acme.test,sales@acme.test">Mail</a>'));
    }

    public function test_entity_encoded_addresses_are_decoded(): void
    {
        $this->assertSame(['office@acme.test'], $this->emails('<p>Write: &#111;ffice&#64;acme&period;test</p>'));
        $this->assertSame(['hello@acme.test'], $this->emails('<p>hello&commat;acme.test</p>'));
    }

    public function test_plain_text_and_structured_data_addresses_are_found_lowercased(): void
    {
        $html = '<script type="application/ld+json">{"@type":"Organization","email":"Contact@ACME.test"}</script><p>Sales: SALES@acme.test.</p>';

        $this->assertSame(['sales@acme.test', 'contact@acme.test'], $this->emails($html));
    }

    public function test_a_cloudflare_protected_address_is_decoded(): void
    {
        $key = 0x2A;
        $hex = sprintf('%02x', $key).implode('', array_map(static fn (string $c): string => sprintf('%02x', ord($c) ^ $key), str_split('info@acme.test')));

        $this->assertSame(['info@acme.test'], $this->emails('<a href="/cdn-cgi/l/email-protection#'.$hex.'"><span class="__cf_email__" data-cfemail="'.$hex.'">[email&#160;protected]</span></a>'));
    }

    public function test_a_subdomain_of_the_company_is_allowed_a_foreign_domain_is_not(): void
    {
        $html = '<p>info@mail.acme.test, founder@gmail.com, info@acme.test.evil.example, info@notacme.test, bd@acme.testing</p>';

        $this->assertSame(['info@mail.acme.test'], $this->emails($html));
    }

    public function test_role_mailboxes_nobody_decides_in_are_dropped(): void
    {
        $blocked = [
            'noreply', 'no-reply', 'donotreply', 'do-not-reply', 'privacy', 'gdpr', 'dpo', 'dataprotection', 'abuse',
            'postmaster', 'webmaster', 'hostmaster', 'careers', 'career', 'jobs', 'job', 'hr', 'cv', 'recruit', 'talent',
            'vacancy', 'vacancies', 'press', 'media', 'pr', 'invoice', 'invoices', 'billing', 'accounts', 'accounting',
            'legal', 'compliance', 'security', 'support', 'help', 'helpdesk', 'servicedesk',
            // starting with one of them
            'noreply-notifications', 'recruitment', 'support.eu', 'hr.team', 'pr-office', 'careers2026', 'job.apply',
        ];
        $html = implode(' ', array_map(static fn (string $l): string => "{$l}@acme.test", $blocked));

        $this->assertSame([], $this->emails($html));
    }

    public function test_a_short_blocked_word_does_not_drop_a_longer_word(): void
    {
        // "pr" and "hr" are role mailboxes, "projects" and "hrvoje" are not.
        $this->assertSame(['projects@acme.test', 'hrvoje@acme.test'], $this->emails('<p>projects@acme.test hrvoje@acme.test</p>'));
    }

    public function test_addresses_are_ranked_sales_first_and_unknown_ones_last(): void
    {
        $html = '<p>jane.doe@acme.test mail@acme.test general@acme.test inquiries@acme.test enquiries@acme.test office@acme.test'
            .' hello@acme.test contacts@acme.test contact@acme.test info@acme.test partnerships@acme.test partnership@acme.test'
            .' partners@acme.test partner@acme.test bd@acme.test business@acme.test sales@acme.test</p>';

        $this->assertSame([
            'sales@acme.test', 'business@acme.test', 'bd@acme.test', 'partner@acme.test', 'partners@acme.test',
            'partnership@acme.test', 'partnerships@acme.test', 'info@acme.test', 'contact@acme.test', 'contacts@acme.test',
            'hello@acme.test', 'office@acme.test', 'enquiries@acme.test', 'inquiries@acme.test', 'general@acme.test',
            'mail@acme.test', 'jane.doe@acme.test',
        ], $this->emails($html));
    }

    public function test_a_ranked_word_with_a_suffix_keeps_its_rank(): void
    {
        $this->assertSame(['sales.eu@acme.test', 'info-de@acme.test', 'anna@acme.test'], $this->emails('<p>anna@acme.test info-de@acme.test sales.eu@acme.test</p>'));
    }

    public function test_image_names_and_overlong_addresses_are_not_emails(): void
    {
        $long = 'info@'.str_repeat(str_repeat('a', 60).'.', 4).'acme.test'; // a subdomain, but longer than 254
        $html = '<img src="/img/logo@2x.png"><img srcset="hero@3x.acme.test.webp 3x"><p>'.$long.'</p>';

        $this->assertGreaterThan(254, strlen($long));
        $this->assertSame([], $this->emails($html));
    }

    public function test_each_address_is_kept_once_with_the_page_it_was_first_seen_on(): void
    {
        $emails = (new EmailExtractor)->fromPages([
            ['url' => self::HOME, 'html' => '<p>No address here.</p>'],
            ['url' => 'https://acme.test/contact', 'html' => '<a href="mailto:sales@acme.test">sales@acme.test</a>'],
            ['url' => 'https://acme.test/impressum', 'html' => '<p>sales@acme.test</p>'],
        ], 'acme.test');

        $this->assertCount(1, $emails);
        $this->assertSame('https://acme.test/contact', $emails[0]->pageUrl);
    }

    public function test_the_contact_is_named_as_a_team_never_as_a_person(): void
    {
        $emails = (new EmailExtractor)->fromPages([['url' => self::HOME, 'html' => '<p>sales@acme.test partners@acme.test info@acme.test john.smith@acme.test</p>']], 'acme.test');

        $this->assertSame(['Sales team', 'Partners team', 'Info team', 'John.smith team'], array_map(static fn (SiteEmail $e): string => $e->teamName(), $emails));
        $this->assertSame(['bd', 'bd', 'other', 'other'], array_map(static fn (SiteEmail $e): string => $e->roleType, $emails));
        $this->assertSame('acme.test', $emails[0]->domain());
    }
}
