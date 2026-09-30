<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PageStatus;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\Tidy\ContactFinder;
use App\Domains\Advisor\Outreach\Services\Tidy\MailHost;
use App\Domains\Advisor\Outreach\Services\Tidy\SiteEmail;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Brief 2026-09-30 §2: a site address counts only when its domain takes mail (MX, or else an A record). */
class ContactFinderTest extends TestCase
{
    /** The fake lookup of the test: `asked` lists the domains it was asked about. */
    private MailHost $mail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    /** @param  array<int, string>  $mailDomains  domains that take mail */
    private function mailDomains(array $mailDomains): void
    {
        $this->mail = new class($mailDomains) extends MailHost
        {
            /** @var array<int, string> */
            public array $asked = [];

            /** @param  array<int, string>  $domains */
            public function __construct(private readonly array $domains) {}

            public function receivesMail(string $domain): bool
            {
                $this->asked[] = $domain;

                return in_array($domain, $this->domains, true);
            }
        };
        $this->app->instance(MailHost::class, $this->mail);
    }

    private function site(string $home, string $contact = ''): void
    {
        Http::fake([
            'https://acme.test/' => Http::response('<html><body>'.$home.'<a href="/contact">Contact</a></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.test/contact' => Http::response('<html><body>'.$contact.'</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);
    }

    public function test_the_best_address_of_a_mail_domain_is_found_with_its_page(): void
    {
        $this->mailDomains(['acme.test']);
        $this->site('<p>anna@acme.test</p>', '<a href="mailto:sales@acme.test">Sales</a>');

        $result = app(ContactFinder::class)->find('acme.test');

        $this->assertTrue($result->site->readable());
        $this->assertSame(['sales@acme.test', 'anna@acme.test'], array_map(static fn (SiteEmail $e): string => $e->email, $result->emails));
        $this->assertSame('https://acme.test/contact', $result->emails[0]->pageUrl);
        $this->assertSame(['acme.test'], $this->mail->asked, 'one lookup per domain');
    }

    public function test_an_address_whose_domain_takes_no_mail_is_no_email(): void
    {
        $this->mailDomains([]);
        $this->site('<p>info@acme.test</p>');

        $result = app(ContactFinder::class)->find('acme.test');

        $this->assertSame([], $result->emails);
        $this->assertTrue($result->site->readable());
    }

    public function test_each_domain_is_checked_on_its_own(): void
    {
        $this->mailDomains(['mail.acme.test']);
        $this->site('<p>info@acme.test</p><p>office@mail.acme.test</p>');

        $result = app(ContactFinder::class)->find('acme.test');

        $this->assertSame(['office@mail.acme.test'], array_map(static fn (SiteEmail $e): string => $e->email, $result->emails));
    }

    public function test_a_site_without_a_usable_address_is_no_email(): void
    {
        $this->mailDomains(['acme.test']);
        $this->site('<p>careers@acme.test, founder@gmail.com</p>');

        $result = app(ContactFinder::class)->find('acme.test');
        $this->assertTrue($result->site->readable());
        $this->assertSame([], $result->emails);
        $this->assertSame([], $this->mail->asked);
    }

    public function test_no_usable_site_is_named_and_not_searched(): void
    {
        $this->mailDomains(['acme.test']);
        Http::fake(['*' => Http::response('', 404)]);

        $result = app(ContactFinder::class)->find('acme.test');
        $this->assertSame(PageStatus::NotFound, $result->site->status);
        $this->assertSame([], $result->emails);
    }

    public function test_an_unreachable_site_is_not_decided(): void
    {
        $this->mailDomains(['acme.test']);
        Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->expectException(SiteUnreachable::class);
        app(ContactFinder::class)->find('acme.test');
    }

    public function test_the_mx_lookup_accepts_mx_or_a_records_and_honours_a_null_mx(): void
    {
        $mail = new class extends MailHost
        {
            /** @var array<string, array<int, array<string, mixed>>> */
            public array $records = [];

            protected function lookup(string $domain, int $type): array
            {
                return $this->records[$domain.'/'.$type] ?? [];
            }
        };
        $mail->records = [
            'mx.test/'.DNS_MX => [['type' => 'MX', 'target' => 'mail.mx.test', 'pri' => 10]],
            'a-only.test/'.DNS_A => [['type' => 'A', 'ip' => '93.184.216.34']],
            'v6-only.test/'.DNS_AAAA => [['type' => 'AAAA', 'ipv6' => '2606:2800:220:1::1']],
            'null-mx.test/'.DNS_MX => [['type' => 'MX', 'target' => '', 'pri' => 0]],
            'null-mx.test/'.DNS_A => [['type' => 'A', 'ip' => '93.184.216.34']],
        ];

        $this->assertTrue($mail->receivesMail('mx.test'));
        $this->assertTrue($mail->receivesMail('a-only.test'));
        $this->assertTrue($mail->receivesMail('v6-only.test'));
        $this->assertFalse($mail->receivesMail('null-mx.test'), 'RFC 7505: the domain takes no mail');
        $this->assertFalse($mail->receivesMail('nothing.test'));
    }
}
