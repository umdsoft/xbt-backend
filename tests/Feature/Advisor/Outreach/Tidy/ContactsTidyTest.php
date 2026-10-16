<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Services\ContactService;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Services\Tidy\ContactsTidy;
use App\Domains\Advisor\Outreach\Services\Tidy\MailHost;
use App\Domains\Advisor\Outreach\Services\Tidy\TidySummary;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Brief 2026-09-30 §3: every night, «Топилди» leads without an email get one from their site or are archived. */
class ContactsTidyTest extends OutreachTestCase
{
    /** Enough readable text for a page not to be thin. */
    private const TEXT = '<p>Acme builds payment software for banks and retailers across Europe and Central Asia.</p>'
        .'<p>It runs delivery teams in three countries and is growing its engineering office every year.</p>'
        .'<p>Clients include regional banks, retail chains and logistics firms.</p>';

    protected function setUp(): void
    {
        parent::setUp();
        // The dev database has leads of its own: park them in the far future, so no clock travel of a test makes
        // them old enough for the tidy (rolled back after the test).
        $future = (new Company)->fromDateTime(Carbon::parse('2100-01-01'));
        Company::query()->where('stage', Stage::FOUND)->update(['created_at' => $future, 'stage_changed_at' => $future]);
        config(['outreach.pipeline.canary_domain' => 'canary.test']);
        // nodns-* domains do not resolve, private-* ones resolve to a private address, a domain with "boom" breaks
        // the lookup, every other host is public.
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                if (str_contains($host, 'boom')) {
                    throw new RuntimeException('resolver exploded');
                }

                return match (true) {
                    str_contains($host, 'nodns-') => [],
                    str_contains($host, 'private-') => ['10.0.0.9'],
                    default => ['93.184.216.34'],
                };
            }
        });
        // Every domain takes mail except the "nomx" ones; only "withmx" domains have an MX record of their own.
        $this->app->instance(MailHost::class, new class extends MailHost
        {
            public function receivesMail(string $domain): bool
            {
                return ! str_contains($domain, 'nomx');
            }

            public function hasMx(string $domain): bool
            {
                return str_contains($domain, 'withmx');
            }
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /** A «Топилди» lead added $days ago (created and put in its stage then, as CompanyService does). */
    private function lead(array $attrs = [], float $days = 4): Company
    {
        $company = $this->company($this->viloyat(), $attrs + ['domain' => 'lead-'.Str::lower(Str::random(8)).'.test']);
        $at = now()->subMinutes((int) round($days * 24 * 60));
        $company->forceFill(['created_at' => $at, 'stage_changed_at' => $at])->save();

        return $company->fresh();
    }

    /** @param  array<string, string>  $pages  path => body; the home page is "/" */
    private function site(Company $company, array $pages): Closure
    {
        return function (Request $r) use ($company, $pages): ?PromiseInterface {
            foreach ($pages as $path => $body) {
                if ($r->url() === 'https://'.$company->domain.$path) {
                    return Http::response('<html><body>'.$body.'</body></html>', 200, ['Content-Type' => 'text/html']);
                }
            }

            return null;
        };
    }

    /** Whether the canary site answers with page text in fakeSites(). */
    private bool $canaryAnswers = true;

    /**
     * The canary answers unless $canaryAnswers is false (then it cannot be reached); dead-* hosts cannot be reached,
     * blocked-* hosts answer 403, moved-* hosts redirect to new-home.example; otherwise the first route that knows
     * the URL answers, and anything else is 404.
     */
    private function fakeSites(Closure ...$routes): void
    {
        Http::fake(function (Request $r) use ($routes) {
            $host = (string) parse_url($r->url(), PHP_URL_HOST);
            if (str_contains($host, 'canary.test')) {
                return $this->canaryAnswers
                    ? Http::response('<html><body><p>Example Domain</p></body></html>', 200, ['Content-Type' => 'text/html'])
                    : Http::failedConnection('cURL error 7: Failed to connect');
            }
            if (str_contains($host, 'dead-')) {
                return Http::failedConnection('cURL error 28: Operation timed out');
            }
            if (str_contains($host, 'blocked-')) {
                return Http::response('Access denied', 403, ['Content-Type' => 'text/html']);
            }
            if (str_contains($host, 'moved-')) {
                return Http::response('', 301, ['Location' => 'https://new-home.example/en/']);
            }
            foreach ($routes as $route) {
                if (($answer = $route($r)) !== null) {
                    return $answer;
                }
            }

            return Http::response('', 404);
        });
    }

    private function canaryReads(): int
    {
        return Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'canary.test'))->count();
    }

    /** @return array<string, mixed> the payload of the lead's last company.tidy_unread audit */
    private function lastUnread(Company $lead): array
    {
        return $this->audits($lead->id, 'company.tidy_unread')->last()->payload_json;
    }

    private function tidy(int $batch = 300, ?Carbon $until = null, bool $ignoreAge = false): TidySummary
    {
        return app(ContactsTidy::class)->run($batch, $until ?? now()->addHour(), $ignoreAge);
    }

    /** @return Collection<int, AuditEntry> */
    private function audits(string $entityId, string $action): Collection
    {
        return AuditEntry::query()->where('entity_id', $entityId)->where('action', $action)->orderBy('created_at')->get();
    }

    /** @return array<string, mixed> the company.tidy_archived payload, which carries the precise cause */
    private function assertArchived(Company $lead, string $reason): array
    {
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage);
        $audit = $this->audits($lead->id, 'company.stage_changed')->last();
        $this->assertEquals(['from' => Stage::FOUND, 'to' => Stage::CLOSED_NO_CONTACT, 'reason' => $reason], $audit->payload_json);
        $this->assertSame('system', $audit->actor);
        $archived = $this->audits($lead->id, 'company.tidy_archived')->sole();
        $this->assertSame('system', $archived->actor);
        $this->assertSame($reason, $archived->payload_json['reason']);

        return $archived->payload_json;
    }

    private function assertUntouched(Company $lead): void
    {
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertSame(0, Contact::query()->where('company_id', $lead->id)->where('email_status', 'verified')->count());
        $this->assertCount(0, AuditEntry::query()->where('entity_id', $lead->id)->where('actor', 'system')->get());
    }

    public function test_an_email_on_the_site_is_recorded_as_a_team_contact_and_the_lead_stays_found(): void
    {
        $lead = $this->lead();
        $this->fakeSites($this->site($lead, [
            '/' => '<p>Welcome</p><a href="/contact-us">Contact</a>',
            '/contact-us' => '<a href="mailto:info@'.$lead->domain.'">info</a> <a href="mailto:sales@'.$lead->domain.'?subject=Hi">sales</a>',
        ]));

        $summary = $this->tidy();

        $this->assertSame(1, $summary->emails);
        $contact = Contact::query()->where('company_id', $lead->id)->sole();
        $this->assertSame('sales@'.$lead->domain, $contact->email);
        $this->assertSame('Sales team', $contact->full_name);
        $this->assertSame('bd', $contact->role_type);
        $this->assertSame('verified', $contact->email_status);
        $this->assertNotNull($contact->verified_at);
        $this->assertNull($contact->language);
        $found = $this->audits($contact->id, 'contact.found_on_site')->sole();
        $this->assertSame('system', $found->actor);
        $this->assertEquals(['company_id' => $lead->id, 'email' => $contact->email, 'source_url' => 'https://'.$lead->domain.'/contact-us'], $found->payload_json);
        $this->assertSame('system', $this->audits($contact->id, 'contact.created')->sole()->actor);
        // The lead stays found: the pipeline's verify step picks it up.
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertTrue(app(PipelineQueries::class)->toVerify()->whereKey($lead->id)->exists());
    }

    public function test_a_site_without_a_usable_address_archives_the_lead(): void
    {
        $lead = $this->lead();
        $this->fakeSites($this->site($lead, ['/' => self::TEXT.'<p>careers@'.$lead->domain.' and someone@gmail.com</p>']));

        $summary = $this->tidy();

        $this->assertArchived($lead, 'no_email_on_site');
        $this->assertSame(1, $summary->archived['no_email_on_site']);
        $this->assertSame(0, Contact::query()->where('company_id', $lead->id)->count());
    }

    public function test_an_address_whose_domain_takes_no_mail_archives_the_lead(): void
    {
        $lead = $this->lead(['domain' => 'lead-nomx-'.Str::lower(Str::random(6)).'.test']);
        $this->fakeSites($this->site($lead, ['/' => self::TEXT.'<p>info@'.$lead->domain.'</p>']));

        $this->tidy();

        $this->assertArchived($lead, 'no_email_on_site');
    }

    public function test_a_missing_home_page_archives_the_lead_as_no_site_naming_the_cause(): void
    {
        $lead = $this->lead();
        $this->fakeSites(); // 404 on the apex and on www

        $summary = $this->tidy();

        $this->assertEquals(['reason' => 'no_site', 'status' => 'not_found', 'http_status' => 404], $this->assertArchived($lead, 'no_site'));
        $this->assertSame(1, $summary->archived['no_site']);
    }

    public function test_a_page_that_is_not_html_or_has_no_text_and_no_address_is_no_site(): void
    {
        $pdf = $this->lead();
        $thin = $this->lead();
        $this->fakeSites(
            fn (Request $r) => str_contains($r->url(), $pdf->domain) ? Http::response('%PDF', 200, ['Content-Type' => 'application/pdf']) : null,
            $this->site($thin, ['/' => '<div id="app"></div>']),
        );

        $this->tidy();

        $this->assertSame('not_html', $this->assertArchived($pdf, 'no_site')['status']);
        $this->assertSame('thin', $this->assertArchived($thin, 'no_site')['status']);
    }

    public function test_a_thin_page_with_an_address_still_gives_the_address(): void
    {
        $lead = $this->lead();
        $this->fakeSites($this->site($lead, ['/' => '<a href="mailto:info@'.$lead->domain.'"></a><div id="app"></div>']));

        $this->assertSame(1, $this->tidy()->emails);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
    }

    public function test_an_oversized_home_page_is_searched_not_archived(): void
    {
        $lead = $this->lead();
        $body = '<html><body><a href="mailto:sales@'.$lead->domain.'">Sales</a><!--'.str_repeat('x', 900_000).'--></body></html>';
        $this->fakeSites(fn (Request $r) => $r->url() === 'https://'.$lead->domain.'/'
            ? Http::response($body, 200, ['Content-Type' => 'text/html', 'Content-Length' => (string) strlen($body)])
            : null);

        $this->assertSame(1, $this->tidy()->emails);
        $this->assertSame('sales@'.$lead->domain, Contact::query()->where('company_id', $lead->id)->sole()->email);
    }

    public function test_a_site_that_moved_to_another_domain_is_archived_with_the_new_host(): void
    {
        $lead = $this->lead(['domain' => 'moved-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertEquals(
            ['reason' => 'site_moved', 'status' => 'moved_off_site', 'target_host' => 'new-home.example'],
            $this->assertArchived($lead, 'site_moved'),
        );
        $this->assertSame(1, $summary->archived['site_moved']);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'new-home.example'));
    }

    /** A lead whose site answers 404 behind the others (lowest ICP): a real site answering after them in the run. */
    private function answeringLeadLast(): Company
    {
        return $this->lead(['icp_score' => 1]);
    }

    public function test_a_domain_that_does_not_resolve_counts_nights_and_is_archived_as_no_dns_on_the_third(): void
    {
        $this->night('2031-03-01');
        $lead = $this->lead(['domain' => 'nodns-'.Str::lower(Str::random(8)).'.test', 'icp_score' => 90]);
        $this->fakeSites();
        foreach (['2031-03-01', '2031-03-02'] as $date) {
            $this->night($date);
            $this->answeringLeadLast();
            $summary = $this->tidy();
            $this->assertSame([1, 0], [$summary->archived['no_site'], $summary->archived['no_dns']], 'only the answering lead is archived');
            $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        }
        $this->assertEquals(['night' => '2031-03-02', 'cause' => 'no_dns', 'status' => 'no_dns'], $this->lastUnread($lead));

        $this->night('2031-03-03');
        $this->answeringLeadLast();
        $summary = $this->tidy();

        $this->assertEquals(['reason' => 'no_dns', 'nights' => 3, 'status' => 'no_dns'], $this->assertArchived($lead, 'no_dns'));
        $this->assertSame(1, $summary->archived['no_dns']);
    }

    public function test_a_no_dns_night_is_never_written_on_the_canary_alone(): void
    {
        $lead = $this->lead(['domain' => 'nodns-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites(); // the canary answers, but no company site answers after this lead

        $summary = $this->tidy();

        $this->assertSame(1, $summary->noDns);
        $this->assertNull($summary->stopped);
        $this->assertUntouched($lead);
    }

    public function test_a_host_resolving_only_to_non_public_addresses_counts_nights_like_an_unreachable_one(): void
    {
        $this->night('2031-03-01');
        $lead = $this->lead(['domain' => 'private-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites();

        $this->assertSame(1, $this->tidy()->unreachable);
        $this->assertEquals(['night' => '2031-03-01', 'cause' => 'non_public', 'status' => 'non_public'], $this->lastUnread($lead));
        $this->night('2031-03-02');
        $this->tidy();
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->night('2031-03-03');
        $this->tidy();

        $this->assertEquals(['reason' => 'site_unreachable', 'nights' => 3, 'status' => 'non_public'], $this->assertArchived($lead, 'site_unreachable'));
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $lead->domain));
    }

    public function test_after_a_positive_canary_every_could_not_look_result_counts_toward_the_stop(): void
    {
        // The reviewer's probe: 10 unreachable, the canary answers, then our DNS dies (20 names do not resolve).
        $dead = $this->failingLeads(10, 90);
        $noDns = $this->failingLeads(20, 70, 'nodns-');
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(TidySummary::STOPPED_UNREAD, $summary->stopped);
        $this->assertSame(0, array_sum($summary->archived));
        $this->assertSame(10, $summary->unreachable);
        $this->assertSame(10, $summary->noDns, 'the 10 read after the canary are left, the other 10 are not read');
        $dead->each(fn (Company $l) => $this->assertCount(1, $this->audits($l->id, 'company.tidy_unread'), 'written on the fresh canary'));
        $this->assertNoneRecorded($noDns);
        $this->assertSame(1, $this->canaryReads());
    }

    public function test_a_lead_younger_than_three_days_is_untouched(): void
    {
        $young = $this->lead(days: 2.9);
        $old = $this->lead(days: 3.01);
        $this->fakeSites();

        $this->tidy();

        $this->assertUntouched($young);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $young->domain));
        $this->assertArchived($old, 'no_site');
    }

    public function test_the_age_counts_from_the_last_stage_change_when_there_is_one(): void
    {
        $moved = $this->lead(); // created long ago...
        $moved->forceFill(['stage_changed_at' => now()->subDays(2)])->save(); // ...but in «Топилди» only for 2 days
        $this->fakeSites();

        $this->tidy();

        $this->assertUntouched($moved);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $moved->domain));
    }

    public function test_without_a_stage_change_the_age_counts_from_creation_in_the_right_time_zone(): void
    {
        // created_at is a naive UTC timestamp, the session zone is Asia/Tashkent: a 5-hour slip would flip these.
        $young = $this->lead(days: 2.9);
        $old = $this->lead(days: 3.01);
        foreach ([$young, $old] as $lead) {
            $lead->forceFill(['stage_changed_at' => null])->save();
        }
        $this->fakeSites();

        $this->tidy();

        $this->assertUntouched($young);
        $this->assertArchived($old, 'no_site');
    }

    public function test_a_lead_reopened_from_no_contact_by_a_person_is_never_archived_again(): void
    {
        $owner = $this->viloyat();
        $lead = $this->lead(['owner_user_id' => $owner->id]);
        $this->fakeSites();
        $this->tidy();
        $this->assertArchived($lead, 'no_site');

        app(StageMachine::class)->move(Actor::ui($owner), $lead->id, Stage::FOUND); // a person's decision
        $this->travel(10)->days();
        $this->tidy();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertCount(1, $this->audits($lead->id, 'company.stage_changed')->filter(fn (AuditEntry $a): bool => $a->payload_json['to'] === Stage::CLOSED_NO_CONTACT));
    }

    public function test_a_lead_reopened_by_the_system_is_not_archived_again_either(): void
    {
        $lead = $this->lead(['stage' => Stage::CLOSED_NO_CONTACT]);
        $contact = $this->contact($lead, ['email_status' => 'unknown']);
        app(ContactService::class)->upsert(Actor::system(), ['company_id' => $lead->id, 'contact_id' => $contact->id, 'email_status' => 'verified']);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $contact->forceFill(['email_status' => 'invalid'])->save(); // the address bounced later
        $this->travel(10)->days();
        $this->fakeSites();

        $this->tidy();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $lead->domain));
    }

    public function test_a_lead_with_a_verified_email_is_untouched_one_with_unverified_emails_is_searched(): void
    {
        $verified = $this->lead();
        $this->contact($verified, ['email_status' => 'verified']);
        $catchAll = $this->lead();
        $this->contact($catchAll, ['email_status' => 'catch_all']);
        $this->fakeSites($this->site($catchAll, ['/' => '<p>office@'.$catchAll->domain.'</p>']));

        $this->tidy();

        $this->assertSame(Stage::FOUND, $verified->fresh()->stage);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $verified->domain));
        $this->assertSame('Office team', Contact::query()->where('company_id', $catchAll->id)->where('email_status', 'verified')->sole()->full_name);
    }

    public function test_leads_in_other_stages_are_untouched(): void
    {
        $verified = $this->lead(['stage' => Stage::VERIFIED]);
        $declined = $this->lead(['stage' => Stage::CLOSED_DECLINED]);
        $archived = $this->lead(['stage' => Stage::CLOSED_NO_CONTACT]);
        $this->fakeSites();

        $this->tidy();

        $this->assertSame(Stage::VERIFIED, $verified->fresh()->stage);
        $this->assertSame(Stage::CLOSED_DECLINED, $declined->fresh()->stage);
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $archived->fresh()->stage);
        Http::assertNothingSent();
    }

    /** Moves the clock to 01:00 Tashkent time of $date (the scheduled run); leads are created after it, never before. */
    private function night(string $date, string $time = '01:00'): void
    {
        $this->travelTo(Carbon::parse($date.' '.$time, 'Asia/Tashkent'));
    }

    public function test_an_unreachable_site_is_archived_only_on_its_third_night(): void
    {
        $this->night('2031-03-01');
        $lead = $this->lead(['domain' => 'dead-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites();

        $this->assertSame(1, $this->tidy()->unreachable);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->travel(2)->hours();
        $this->tidy(); // a second run the same night is the same night
        $this->assertSame(['2031-03-01', '2031-03-01'], $this->audits($lead->id, 'company.tidy_unread')->map(fn (AuditEntry $a) => $a->payload_json['night'])->all());
        $this->assertSame('unreachable', $this->lastUnread($lead)['cause']);
        $this->assertStringStartsWith('connect:', $this->lastUnread($lead)['error']);

        $this->night('2031-03-02');
        $this->tidy();
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->night('2031-03-03');
        $summary = $this->tidy();

        $archived = $this->assertArchived($lead, 'site_unreachable');
        $this->assertSame(3, $archived['nights']);
        $this->assertStringStartsWith('connect:', $archived['error']);
        $this->assertSame(1, $summary->archived['site_unreachable']);
    }

    public function test_a_blocked_site_counts_nights_like_an_unreachable_one_and_is_archived_as_site_blocked(): void
    {
        $this->night('2031-03-01');
        $lead = $this->lead(['domain' => 'blocked-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites();

        $this->assertSame(1, $this->tidy()->blocked);
        $this->assertEquals(['night' => '2031-03-01', 'cause' => 'blocked', 'status' => 'blocked', 'http_status' => 403], $this->lastUnread($lead));
        $this->night('2031-03-02');
        $this->tidy();
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->night('2031-03-03');
        $summary = $this->tidy();

        $this->assertEquals(
            ['reason' => 'site_blocked', 'nights' => 3, 'status' => 'blocked', 'http_status' => 403],
            $this->assertArchived($lead, 'site_blocked'),
        );
        $this->assertSame(1, $summary->archived['site_blocked']);
    }

    public function test_unreachable_and_blocked_nights_add_up_and_the_last_cause_names_the_archive(): void
    {
        $this->night('2031-03-01');
        $domain = 'dead-'.Str::lower(Str::random(8)).'.test';
        $lead = $this->lead(['domain' => $domain]);
        $this->fakeSites();
        $this->tidy();
        $this->night('2031-03-02');
        $this->tidy();

        $lead->forceFill(['domain' => str_replace('dead-', 'blocked-', $domain)])->save(); // the far side now refuses instead
        $this->night('2031-03-03');
        $this->tidy();

        $this->assertArchived($lead, 'site_blocked');
    }

    public function test_nights_before_a_stage_change_do_not_count(): void
    {
        $this->night('2031-03-01');
        $lead = $this->lead(['domain' => 'dead-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites();
        $this->tidy();
        $this->night('2031-03-02');
        $this->tidy();
        $this->assertCount(2, $this->audits($lead->id, 'company.tidy_unread'));

        $this->night('2031-03-02', '12:00');
        $lead->forceFill(['stage_changed_at' => now()])->save(); // the lead moved (e.g. by a person) after those nights

        foreach (['2031-03-06', '2031-03-07'] as $date) { // old enough again, but only 1 and 2 nights since the change
            $this->night($date);
            $this->tidy();
        }
        $this->assertCount(4, $this->audits($lead->id, 'company.tidy_unread'));
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->night('2031-03-08');
        $this->tidy();
        $this->assertArchived($lead, 'site_unreachable');
    }

    /** @return Collection<int, Company> $count leads whose $prefix-* site fails in its way, best ICP first */
    private function failingLeads(int $count, int $firstIcp = 90, string $prefix = 'dead-'): Collection
    {
        return collect(range(0, $count - 1))->map(fn (int $i): Company => $this->lead([
            'domain' => $prefix.$i.'-'.Str::lower(Str::random(6)).'.test', 'icp_score' => $firstIcp - $i,
        ]));
    }

    /** @param  iterable<Company>  $leads */
    private function assertNoneRecorded(iterable $leads): void
    {
        foreach ($leads as $lead) {
            $this->assertUntouched($lead);
        }
    }

    public function test_ten_sites_we_could_not_read_and_a_silent_canary_stop_the_run_touching_no_lead(): void
    {
        // Every kind counts toward the 10: unreachable, blocked, no DNS and a host on a non-public address.
        $failing = $this->failingLeads(4)->merge($this->failingLeads(3, 80, 'blocked-'))
            ->merge($this->failingLeads(2, 70, 'nodns-'))->merge($this->failingLeads(2, 60, 'private-'));
        $healthy = $this->lead(['icp_score' => 10]);
        $this->canaryAnswers = false;
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(TidySummary::STOPPED_NETWORK, $summary->stopped);
        $this->assertSame([5, 3, 2], [$summary->unreachable, $summary->blocked, $summary->noDns], 'the 10th was a non-public host');
        $this->assertSame(0, array_sum($summary->archived));
        $this->assertNoneRecorded([...$failing, $healthy]);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $healthy->domain));
        $this->assertSame(2, $this->canaryReads(), 'https + www, once');
    }

    public function test_our_dns_being_down_archives_nothing(): void
    {
        // Every name fails to resolve on our side: that must never read as "these companies have no site".
        $failing = $this->failingLeads(12, 90, 'nodns-');
        $this->canaryAnswers = false;
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(TidySummary::STOPPED_NETWORK, $summary->stopped);
        $this->assertSame(0, array_sum($summary->archived));
        $this->assertNoneRecorded($failing);
    }

    public function test_when_the_canary_answers_the_unreachable_sites_are_theirs_and_the_run_goes_on(): void
    {
        $dead = $this->failingLeads(12);
        $healthy = $this->lead(['icp_score' => 10]);
        $this->fakeSites($this->site($healthy, ['/' => '<p>hello@'.$healthy->domain.'</p>']));

        $summary = $this->tidy();

        $this->assertNull($summary->stopped);
        $this->assertSame(12, $summary->unreachable);
        $dead->each(fn (Company $l) => $this->assertCount(1, $this->audits($l->id, 'company.tidy_unread')));
        $this->assertSame(1, $summary->emails);
        $this->assertSame(1, $this->canaryReads(), 'asked once: https answered');
    }

    public function test_a_cdn_blocking_us_stops_the_run_even_while_the_canary_answers(): void
    {
        $blocked = $this->failingLeads(21, 90, 'blocked-');
        $healthy = $this->lead(['icp_score' => 10]);
        $this->fakeSites($this->site($healthy, ['/' => '<p>hello@'.$healthy->domain.'</p>']));

        $summary = $this->tidy();

        // 10 blocked → the canary answers → 10 more blocked → stop: nobody gets a night, the rest is not read.
        $this->assertSame(TidySummary::STOPPED_UNREAD, $summary->stopped);
        $this->assertSame(20, $summary->blocked);
        $this->assertNoneRecorded([...$blocked, $healthy]);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), (string) $blocked->last()->domain));
        $this->assertSame(1, $this->canaryReads());
    }

    public function test_a_readable_site_ends_the_streak_without_asking_the_canary(): void
    {
        $first = $this->failingLeads(9, 90);
        $this->lead(['icp_score' => 50]);
        $second = $this->failingLeads(9, 40, 'blocked-');
        $this->lead(['icp_score' => 10]);
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(9, $summary->unreachable);
        $this->assertSame(9, $summary->blocked);
        $this->assertSame(2, $summary->archived['no_site']);
        $first->merge($second)->each(fn (Company $l) => $this->assertCount(1, $this->audits($l->id, 'company.tidy_unread')));
        $this->assertSame(0, $this->canaryReads());
    }

    public function test_sites_we_could_not_read_at_the_end_of_a_run_ask_the_canary_first(): void
    {
        $dead = $this->failingLeads(3);
        $this->canaryAnswers = false;
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(TidySummary::STOPPED_NETWORK, $summary->stopped);
        $this->assertSame(3, $summary->unreachable);
        $this->assertNoneRecorded($dead);
    }

    public function test_one_leads_unexpected_error_does_not_stop_the_run(): void
    {
        Exceptions::fake();
        $broken = $this->lead(['domain' => 'boom-'.Str::lower(Str::random(6)).'.test', 'icp_score' => 90]);
        $next = $this->lead(['icp_score' => 10]);
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(1, $summary->failed);
        $this->assertSame(Stage::FOUND, $broken->fresh()->stage);
        $this->assertArchived($next, 'no_site');
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'resolver exploded');
    }

    public function test_the_batch_takes_the_best_leads_first_and_the_rest_wait(): void
    {
        $low = $this->lead(['icp_score' => 20]);
        $high = $this->lead(['icp_score' => 80]);
        $this->fakeSites();

        $this->tidy(batch: 1);

        $this->assertArchived($high, 'no_site');
        $this->assertSame(Stage::FOUND, $low->fresh()->stage);
    }

    public function test_the_time_budget_stops_the_run(): void
    {
        $lead = $this->lead();
        $this->fakeSites();

        $summary = $this->tidy(until: now()->subSecond());

        $this->assertSame(TidySummary::STOPPED_TIME, $summary->stopped);
        $this->assertUntouched($lead);
    }

    public function test_an_address_the_crm_already_knows_is_not_recorded_again(): void
    {
        $other = $this->lead(['stage' => Stage::VERIFIED]);
        $lead = $this->lead();
        $this->contact($lead, ['email' => 'info@'.$lead->domain, 'email_status' => 'invalid', 'full_name' => 'Old Bounce']);
        $this->contact($other, ['email' => 'sales@'.$lead->domain]);
        $this->fakeSites($this->site($lead, ['/' => '<p>sales@'.$lead->domain.' info@'.$lead->domain.' anna@'.$lead->domain.'</p>']));

        $this->tidy();

        // sales@ belongs to another lead, info@ bounced here: the next address is recorded.
        $this->assertSame('anna@'.$lead->domain, Contact::query()->where('company_id', $lead->id)->where('email_status', 'verified')->sole()->email);
        $this->assertSame('Old Bounce', Contact::query()->where('email', 'info@'.$lead->domain)->sole()->full_name);
    }

    public function test_a_site_showing_only_known_addresses_is_skipped_not_archived(): void
    {
        $lead = $this->lead();
        $this->contact($lead, ['email' => 'info@'.$lead->domain, 'email_status' => 'catch_all']);
        $this->fakeSites($this->site($lead, ['/' => '<p>info@'.$lead->domain.'</p>']));

        $summary = $this->tidy();

        $this->assertSame(1, $summary->skipped);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertSame('catch_all', Contact::query()->where('company_id', $lead->id)->sole()->email_status);
    }

    public function test_a_lead_with_two_active_unverified_contacts_is_skipped(): void
    {
        $lead = $this->lead();
        $this->contact($lead, ['email_status' => 'catch_all']);
        $this->contact($lead, ['email_status' => 'unknown']);
        $this->fakeSites($this->site($lead, ['/' => '<p>sales@'.$lead->domain.'</p>']));

        $summary = $this->tidy();

        $this->assertSame(1, $summary->skipped);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertSame(0, Contact::query()->where('company_id', $lead->id)->where('email_status', 'verified')->count());
    }

    public function test_a_lead_that_got_an_email_during_the_run_is_not_archived(): void
    {
        $lead = $this->lead();
        Http::fake(function (Request $r) use ($lead) {
            if ($r->url() === 'https://'.$lead->domain.'/') {
                $this->contact($lead->fresh(), ['email_status' => 'verified']); // added by a person meanwhile
            }

            return Http::response('', 404);
        });

        $summary = $this->tidy();

        $this->assertSame(1, $summary->skipped);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
    }

    public function test_the_summary_line_names_every_count(): void
    {
        $archived = ['no_email_on_site' => 3, 'no_site' => 1, 'site_moved' => 1, 'site_unreachable' => 0, 'site_blocked' => 2, 'no_dns' => 1];
        $line = (new TidySummary(2, $archived, 4, 5, 6, 1, 0, TidySummary::STOPPED_UNREAD))->line();

        $this->assertSame(
            'emails found 2; archived 8 (no_email_on_site 3, no_site 1, site_moved 1, site_unreachable 0, site_blocked 2, no_dns 1); '
            .'unreachable 4; blocked 5; no dns 6; skipped 1; failed 0; stopped: unread',
            $line,
        );
    }

    public function test_a_lead_that_got_an_email_while_its_night_was_held_is_not_counted(): void
    {
        $lead = $this->lead(['domain' => 'dead-'.Str::lower(Str::random(8)).'.test']);
        Http::fake(function (Request $r) use ($lead) {
            if (str_contains($r->url(), 'canary.test')) {
                $this->contact($lead->fresh(), ['email_status' => 'verified']); // added by a person meanwhile

                return Http::response('<html><body><p>Example</p></body></html>', 200, ['Content-Type' => 'text/html']);
            }

            return Http::failedConnection('cURL error 28: Operation timed out');
        });

        $summary = $this->tidy();

        $this->assertSame(1, $summary->skipped);
        $this->assertCount(0, $this->audits($lead->id, 'company.tidy_unread'));
    }

    // ── Owner request 2026-10-16: unstick «Топилди» leads whose sheet address was never verified ─────────────────

    public function test_an_unverified_sheet_address_published_on_the_own_site_is_verified(): void
    {
        $lead = $this->lead();
        $sheet = $this->contact($lead, ['email' => 'info@'.$lead->domain, 'email_status' => 'unknown', 'full_name' => 'Info']);
        $this->fakeSites($this->site($lead, ['/' => self::TEXT.'<p>Write to info@'.$lead->domain.'</p>']));

        $summary = $this->tidy();

        $this->assertSame(1, $summary->emails);
        $this->assertSame(0, $summary->skipped);
        $fresh = $sheet->fresh();
        $this->assertSame('verified', $fresh->email_status);
        $this->assertNotNull($fresh->verified_at);
        $this->assertSame(1, Contact::query()->where('company_id', $lead->id)->count(), 'no second contact');
        $audit = $this->audits($sheet->id, 'contact.verified')->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame('published_on_own_site', $audit->payload_json['reason']);
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertTrue(app(PipelineQueries::class)->toVerify()->whereKey($lead->id)->exists(), 'VerifyStep takes it on');
    }

    public function test_a_published_address_of_another_lead_or_an_invalid_one_still_waits_for_a_person(): void
    {
        $other = $this->lead(['stage' => Stage::VERIFIED]);
        $lead = $this->lead();
        $this->contact($other, ['email' => 'info@'.$lead->domain, 'email_status' => 'unknown']);
        $this->contact($lead, ['email' => 'sales@'.$lead->domain, 'email_status' => 'invalid']);
        $this->fakeSites($this->site($lead, ['/' => self::TEXT.'<p>info@'.$lead->domain.' sales@'.$lead->domain.'</p>']));

        $summary = $this->tidy();

        $this->assertSame(1, $summary->skipped);
        $this->assertSame(0, Contact::query()->whereIn('email', ['info@'.$lead->domain, 'sales@'.$lead->domain])->where('email_status', 'verified')->count());
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
    }

    public function test_an_own_domain_address_with_mx_is_verified_without_reading_the_site(): void
    {
        $lead = $this->lead(['domain' => 'withmx-'.Str::lower(Str::random(8)).'.test']);
        $sheet = $this->contact($lead, ['email' => 'hello@mail.'.$lead->domain, 'email_status' => 'unknown']);
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(1, $summary->emails);
        $this->assertSame('verified', $sheet->fresh()->email_status);
        $this->assertSame('own_domain_mx', $this->audits($sheet->id, 'contact.verified')->sole()->payload_json['reason']);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $lead->domain));
        $this->assertTrue(app(PipelineQueries::class)->toVerify()->whereKey($lead->id)->exists());
    }

    public function test_free_mail_another_domain_or_no_mx_is_not_verified_and_the_site_is_read(): void
    {
        $free = $this->lead(['domain' => 'withmx-'.Str::lower(Str::random(8)).'.test']);
        $this->contact($free, ['email' => 'acme.withmx@gmail.com', 'email_status' => 'unknown']);
        $mismatch = $this->lead(['domain' => 'withmx-'.Str::lower(Str::random(8)).'.test']);
        $this->contact($mismatch, ['email' => 'info@withmx-elsewhere.test', 'email_status' => 'unknown']);
        $noMx = $this->lead();
        $this->contact($noMx, ['email' => 'info@'.$noMx->domain, 'email_status' => 'unknown']);
        $this->fakeSites();

        $this->tidy();

        foreach ([$free, $mismatch, $noMx] as $lead) {
            $this->assertSame(0, Contact::query()->where('company_id', $lead->id)->where('email_status', 'verified')->count());
            $this->assertCount(0, AuditEntry::query()->where('action', 'contact.verified')->whereIn('entity_id', Contact::query()->where('company_id', $lead->id)->pluck('id'))->get());
            Http::assertSent(fn (Request $r): bool => str_contains($r->url(), $lead->domain));
            $this->assertArchived($lead, 'no_site'); // the site read decides as before
        }
    }

    public function test_the_own_domain_rule_can_be_switched_off(): void
    {
        config(['outreach.tidy.verify_own_domain' => false]);
        $lead = $this->lead(['domain' => 'withmx-'.Str::lower(Str::random(8)).'.test']);
        $sheet = $this->contact($lead, ['email' => 'info@'.$lead->domain, 'email_status' => 'unknown']);
        $this->fakeSites();

        $this->tidy();

        $this->assertSame('unknown', $sheet->fresh()->email_status);
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), $lead->domain));
    }

    public function test_now_reads_young_leads_but_archives_them_only_on_a_readable_site_without_an_email(): void
    {
        $withEmail = $this->lead(days: 0.5);
        $noEmail = $this->lead(days: 0.5);
        $missing = $this->lead(days: 0.5);
        $dead = $this->lead(['domain' => 'dead-'.Str::lower(Str::random(8)).'.test'], days: 0.5);
        $blocked = $this->lead(['domain' => 'blocked-'.Str::lower(Str::random(8)).'.test'], days: 0.5);
        $moved = $this->lead(['domain' => 'moved-'.Str::lower(Str::random(8)).'.test'], days: 0.5);
        $this->fakeSites(
            $this->site($withEmail, ['/' => self::TEXT.'<p>sales@'.$withEmail->domain.'</p>']),
            $this->site($noEmail, ['/' => self::TEXT]),
        );

        $summary = $this->tidy(ignoreAge: true);

        $this->assertSame(1, $summary->emails);
        $this->assertSame(Stage::FOUND, $withEmail->fresh()->stage);
        $this->assertSame(1, Contact::query()->where('company_id', $withEmail->id)->where('email_status', 'verified')->count());
        $this->assertArchived($noEmail, 'no_email_on_site');
        foreach ([$missing, $dead, $blocked, $moved] as $unsure) {
            $this->assertSame(Stage::FOUND, $unsure->fresh()->stage, $unsure->domain);
            $this->assertCount(0, $this->audits($unsure->id, 'company.tidy_unread'), 'no night counted for a young lead');
        }
    }

    public function test_now_keeps_the_rules_for_leads_old_enough(): void
    {
        $old = $this->lead();
        $this->fakeSites();

        $this->tidy(ignoreAge: true);

        $this->assertArchived($old, 'no_site');
    }

    public function test_without_now_young_leads_stay_untouched(): void
    {
        $young = $this->lead(days: 1);
        $this->contact($young, ['email' => 'info@'.$young->domain, 'email_status' => 'unknown']);
        $this->fakeSites($this->site($young, ['/' => self::TEXT.'<p>info@'.$young->domain.'</p>']));

        $this->tidy();

        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $young->domain));
        $this->assertSame('unknown', Contact::query()->where('company_id', $young->id)->sole()->email_status);
    }
}
