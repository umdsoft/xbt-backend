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
    protected function setUp(): void
    {
        parent::setUp();
        // The dev database has leads of its own: make them too young for the tidy (rolled back after the test).
        $now = (new Company)->fromDateTime(now());
        Company::query()->where('stage', Stage::FOUND)->update(['created_at' => $now, 'stage_changed_at' => $now]);
        config(['outreach.pipeline.canary_domain' => 'canary.test']);
        // dead-* domains do not resolve, a domain with "boom" breaks the lookup, every other host is public.
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                if (str_contains($host, 'boom')) {
                    throw new RuntimeException('resolver exploded');
                }

                return str_contains($host, 'dead-') ? [] : ['93.184.216.34'];
            }
        });
        // Every domain takes mail except the "nomx" ones.
        $this->app->instance(MailHost::class, new class extends MailHost
        {
            public function receivesMail(string $domain): bool
            {
                return ! str_contains($domain, 'nomx');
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

    /** Sites answer with the first route that knows the URL; anything else is 404; the canary answers. */
    private function fakeSites(Closure ...$routes): void
    {
        Http::fake(function (Request $r) use ($routes) {
            if (str_contains($r->url(), 'canary.test')) {
                return Http::response('<html><body><p>Example Domain</p></body></html>', 200, ['Content-Type' => 'text/html']);
            }
            foreach ($routes as $route) {
                if (($answer = $route($r)) !== null) {
                    return $answer;
                }
            }

            return Http::response('', 404);
        });
    }

    private function tidy(int $batch = 300, ?Carbon $until = null): TidySummary
    {
        return app(ContactsTidy::class)->run($batch, $until ?? now()->addHour());
    }

    /** @return Collection<int, AuditEntry> */
    private function audits(string $entityId, string $action): Collection
    {
        return AuditEntry::query()->where('entity_id', $entityId)->where('action', $action)->orderBy('created_at')->get();
    }

    private function assertArchived(Company $lead, string $reason): void
    {
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage);
        $audit = $this->audits($lead->id, 'company.stage_changed')->last();
        $this->assertEquals(['from' => Stage::FOUND, 'to' => Stage::CLOSED_NO_CONTACT, 'reason' => $reason], $audit->payload_json);
        $this->assertSame('system', $audit->actor);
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
        $this->fakeSites($this->site($lead, ['/' => '<p>careers@'.$lead->domain.' and someone@gmail.com</p>']));

        $summary = $this->tidy();

        $this->assertArchived($lead, 'no_email_on_site');
        $this->assertSame(1, $summary->archived['no_email_on_site']);
        $this->assertSame(0, Contact::query()->where('company_id', $lead->id)->count());
    }

    public function test_an_address_whose_domain_takes_no_mail_archives_the_lead(): void
    {
        $lead = $this->lead(['domain' => 'lead-nomx-'.Str::lower(Str::random(6)).'.test']);
        $this->fakeSites($this->site($lead, ['/' => '<p>info@'.$lead->domain.'</p>']));

        $this->tidy();

        $this->assertArchived($lead, 'no_email_on_site');
    }

    public function test_no_usable_site_archives_the_lead_as_no_site(): void
    {
        $lead = $this->lead();
        $this->fakeSites(); // 404 on the apex and on www

        $summary = $this->tidy();

        $this->assertArchived($lead, 'no_site');
        $this->assertSame(1, $summary->archived['no_site']);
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
        $this->assertSame(['2031-03-01', '2031-03-01'], $this->audits($lead->id, 'company.tidy_unreachable')->map(fn (AuditEntry $a) => $a->payload_json['night'])->all());

        $this->night('2031-03-02');
        $this->tidy();
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->night('2031-03-03');
        $summary = $this->tidy();

        $this->assertArchived($lead, 'site_unreachable');
        $this->assertSame(1, $summary->archived['site_unreachable']);
        $this->assertStringStartsWith('dns:', $this->audits($lead->id, 'company.tidy_unreachable')->last()->payload_json['error']);
    }

    public function test_nights_before_a_stage_change_do_not_count(): void
    {
        $this->night('2031-03-01');
        $lead = $this->lead(['domain' => 'dead-'.Str::lower(Str::random(8)).'.test']);
        $this->fakeSites();
        $this->tidy();
        $this->night('2031-03-02');
        $this->tidy();
        $this->assertCount(2, $this->audits($lead->id, 'company.tidy_unreachable'));

        $this->night('2031-03-02', '12:00');
        $lead->forceFill(['stage_changed_at' => now()])->save(); // the lead moved (e.g. by a person) after those nights

        foreach (['2031-03-06', '2031-03-07'] as $date) { // old enough again, but only 1 and 2 nights since the change
            $this->night($date);
            $this->tidy();
        }
        $this->assertCount(4, $this->audits($lead->id, 'company.tidy_unreachable'));
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->night('2031-03-08');
        $this->tidy();
        $this->assertArchived($lead, 'site_unreachable');
    }

    /** @return Collection<int, Company> $count leads whose domain does not resolve, best ICP first */
    private function deadLeads(int $count, int $firstIcp = 90): Collection
    {
        return collect(range(0, $count - 1))->map(fn (int $i): Company => $this->lead([
            'domain' => 'dead-'.$i.'-'.Str::lower(Str::random(6)).'.test', 'icp_score' => $firstIcp - $i,
        ]));
    }

    public function test_five_unreachable_sites_and_a_silent_canary_stop_the_run_touching_no_lead(): void
    {
        $dead = $this->deadLeads(6);
        $healthy = $this->lead(['icp_score' => 10]);
        Http::fake(fn (Request $r) => str_contains($r->url(), 'canary.test')
            ? Http::failedConnection('cURL error 6: Could not resolve host')
            : Http::response('', 404));

        $summary = $this->tidy();

        $this->assertSame(TidySummary::STOPPED_NETWORK, $summary->stopped);
        $this->assertSame(5, $summary->unreachable);
        foreach ([...$dead, $healthy] as $lead) {
            $this->assertUntouched($lead);
        }
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $healthy->domain));
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'canary.test'))); // https + www, once
    }

    public function test_when_the_canary_answers_the_unreachable_sites_are_theirs_and_the_run_goes_on(): void
    {
        $dead = $this->deadLeads(7);
        $healthy = $this->lead(['icp_score' => 10]);
        $this->fakeSites($this->site($healthy, ['/' => '<p>hello@'.$healthy->domain.'</p>']));

        $summary = $this->tidy();

        $this->assertNull($summary->stopped);
        $this->assertSame(7, $summary->unreachable);
        $dead->each(fn (Company $l) => $this->assertCount(1, $this->audits($l->id, 'company.tidy_unreachable')));
        $this->assertSame(1, $summary->emails);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'canary.test')), 'asked once per run: https answered');
    }

    public function test_a_readable_site_ends_the_unreachable_streak_without_asking_the_canary(): void
    {
        $first = $this->deadLeads(4, 90);
        $this->lead(['icp_score' => 50]);
        $second = $this->deadLeads(4, 40);
        $this->fakeSites();

        $summary = $this->tidy();

        $this->assertSame(8, $summary->unreachable);
        $this->assertSame(1, $summary->archived['no_site']);
        $first->merge($second)->each(fn (Company $l) => $this->assertCount(1, $this->audits($l->id, 'company.tidy_unreachable')));
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'canary.test'));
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
        $line = (new TidySummary(2, ['no_email_on_site' => 3, 'no_site' => 1, 'site_unreachable' => 0], 4, 1, 0, TidySummary::STOPPED_NETWORK))->line();

        $this->assertSame(
            'emails found 2; archived 4 (no_email_on_site 3, no_site 1, site_unreachable 0); unreachable 4; skipped 1; failed 0; stopped: network',
            $line,
        );
    }
}
