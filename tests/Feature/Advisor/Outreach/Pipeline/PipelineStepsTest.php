<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\BrandName;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\NodeOutageCheck;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineStatus;
use App\Domains\Advisor\Outreach\Services\Pipeline\VerifyStep;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Spec 2026-09-29 §4: verify → facts → draft, as the system, drafts only. */
class PipelineStepsTest extends OutreachTestCase
{
    private const HOOK = 'Acme Soft builds payment apps for banks in the Baltic states from its offices in Riga and Vilnius.';

    private const REFUSED = ['detail' => 'validation'];

    protected function setUp(): void
    {
        parent::setUp();
        // The dev database has other leads: park them so each test sees only its own (rolled back after).
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        config([
            'outreach.pipeline.ai_node_url' => 'http://node.test',
            'outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')],
            'outreach.pipeline.max_hook_attempts' => 3,
            'outreach.pipeline.draft_limit' => 0,
        ]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    /** A pipeline-ready lead without contacts. */
    private function bareLead(array $attrs = []): Company
    {
        return $this->company($this->viloyat(), $attrs + [
            'name' => 'Acme Soft', 'domain' => 'acme-'.uniqid().'.test', 'tier' => 'A', 'industry' => 'software',
            'stage' => Stage::VERIFIED, 'sanctions_status' => 'clear', 'country_code' => $this->isolatedCountry()->code,
        ]);
    }

    private function lead(array $attrs = []): Company
    {
        $company = $this->bareLead($attrs);
        $this->contact($company, ['full_name' => 'Jane Doe', 'role_type' => 'cto']);

        return $company;
    }

    private function withFacts(Company $company, string $status = 'ok'): Company
    {
        $company->forceFill(['facts' => [
            'what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => ['Offices in Riga and Vilnius.'],
            'source_url' => 'https://'.$company->domain.'/', 'domain' => $company->domain, 'fetched_at' => now()->toIso8601String(),
            'model' => 'qwen3.6', 'status' => $status,
        ]])->save();

        return $company->fresh();
    }

    /** @return Collection<int, Company> */
    private function leads(int $count, string $facts = 'ok'): Collection
    {
        return collect(range(1, $count))->map(fn (): Company => $this->withFacts($this->lead(), $facts));
    }

    private function sitePage(): PromiseInterface
    {
        return Http::response('<html><body><p>'.str_repeat('Acme Soft builds payment apps for banks. ', 8).'</p></body></html>', 200, ['Content-Type' => 'text/html']);
    }

    private function goodHook(): PromiseInterface
    {
        return Http::response(['ok' => true, 'sentence' => self::HOOK, 'problems' => []]);
    }

    /**
     * @param  array<string, int>  $nonZero
     * @return array<string, int> every outcome FactsStep::run() counts, zero unless given
     */
    private function factsCounts(array $nonZero): array
    {
        return array_replace(['ok' => 0, 'thin' => 0, 'no_site' => 0, 'unreachable' => 0, 'failed' => 0, 'parked' => 0], $nonZero);
    }

    /** @return Collection<int, AuditEntry> the system's audit rows of this action for this lead */
    private function audits(Company $company, string $action): Collection
    {
        return AuditEntry::query()->where('entity', 'company')->where('entity_id', $company->id)
            ->where('action', $action)->where('actor', 'system')->get();
    }

    /** @return Collection<int, string> distinct series of the lead */
    private function seriesOf(Company $company): Collection
    {
        return Message::query()->whereIn('contact_id', Contact::query()->where('company_id', $company->id)->select('id'))
            ->pluck('series_id')->unique()->values();
    }

    public function test_verify_moves_only_leads_with_a_verified_active_contact(): void
    {
        $ready = $this->lead(['stage' => Stage::FOUND]);
        $unverified = $this->company($this->viloyat(), ['stage' => Stage::FOUND]);
        $this->contact($unverified, ['email_status' => 'unknown']);

        $this->assertSame(1, app(VerifyStep::class)->run(200));

        $this->assertSame(Stage::VERIFIED, $ready->fresh()->stage);
        $this->assertSame(Stage::FOUND, $unverified->fresh()->stage);
        $this->assertTrue(AuditEntry::query()->where('entity_id', $ready->id)->where('action', 'company.stage_changed')->where('actor', 'system')->exists());
    }

    public function test_facts_are_read_from_the_site_or_marked_no_site(): void
    {
        $withSite = $this->lead();
        $noSite = $this->lead();
        Http::fake([
            'https://'.$withSite->domain.'/' => $this->sitePage(),
            'https://'.$noSite->domain.'/*' => Http::response('', 404),
            'https://www.'.$noSite->domain.'/*' => Http::response('', 404),
            'node.test/outreach/facts' => Http::response(['what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => ['Offices in Riga.'], 'enough' => true, 'model' => 'qwen3.6']),
        ]);

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame($this->factsCounts(['ok' => 1, 'no_site' => 1]), $counts);
        $this->assertSame('ok', $withSite->fresh()->facts['status']);
        $this->assertSame(['Offices in Riga.'], $withSite->fresh()->facts['facts']);
        $this->assertSame('no_site', $noSite->fresh()->facts['status']);
        $this->assertSame('', $noSite->fresh()->facts['brand_name']);
        $this->assertSame('', $withSite->fresh()->facts['brand_name']); // an older node sends no brand name
        Http::assertSentCount(4); // site, facts call, 2 misses for the no-site lead (home + www)
        foreach ([[$withSite, 'ok'], [$noSite, 'no_site']] as [$lead, $status]) {
            $audit = $this->audits($lead, 'company.facts_extracted');
            $this->assertCount(1, $audit);
            $this->assertSame($status, $audit[0]->payload_json['status']);
            $this->assertFalse($audit[0]->payload_json['rejected']);
        }
    }

    public function test_the_brand_name_the_site_shows_is_stored_and_names_the_company_in_the_letter(): void
    {
        // The CRM holds the registry name; the company calls itself "Forte Group" on its own site.
        $lead = $this->bareLead(['name' => 'ФордэКонсалтинг', 'domain' => 'fortegroup.com']);
        $this->contact($lead, ['full_name' => 'ФордэКонсалтинг', 'role_type' => 'other']); // a mailbox named after the registry name
        $hook = 'Forte Group designs, builds and operates enterprise software for clients in the United States and Europe.';
        Http::fake([
            'https://'.$lead->domain.'/' => Http::response('<html><body><p>'.str_repeat('Forte Group designs, builds and operates enterprise software. ', 6).'</p></body></html>', 200, ['Content-Type' => 'text/html']),
            'node.test/outreach/facts' => Http::response([
                'what_they_do' => 'Forte Group designs, builds and operates enterprise software.', 'facts' => ['Clients in the United States and Europe.'],
                'enough' => true, 'brand_name' => ' Forte Group ', 'model' => 'qwen3.6',
            ]),
            'node.test/outreach/hook' => Http::response(['ok' => true, 'sentence' => $hook, 'problems' => []]),
        ]);

        $this->assertSame($this->factsCounts(['ok' => 1]), app(FactsStep::class)->run(20, Carbon::now()));
        $this->assertSame('Forte Group', $lead->fresh()->facts['brand_name']);
        // "Why was this letter addressed to Forte Group?" is answerable from the audit log.
        $this->assertSame('Forte Group', $this->audits($lead, 'company.facts_extracted')[0]->payload_json['brand_name']);

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['drafted']);

        $messages = Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->orderBy('sequence_step')->get();
        $this->assertCount(3, $messages);
        $this->assertSame('A software development centre for Forte Group in Khorezm, Uzbekistan', $messages[0]->subject);
        $this->assertStringStartsWith('Dear Forte Group team,', $messages[0]->body);
        $this->assertStringContainsString($hook.' That is why', $messages[0]->body);
        $this->assertStringNotContainsString('ФордэКонсалтинг', $messages->map(fn (Message $m): string => $m->subject.$m->body)->implode("\n"));
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/outreach/hook') && $r['company'] === 'Forte Group');
        $this->assertSame('ФордэКонсалтинг', $lead->fresh()->name); // the CRM keeps the registry name
    }

    public function test_a_brand_name_not_on_the_site_of_bad_length_or_with_contact_details_is_dropped(): void
    {
        $leads = collect(range(1, 5))->map(fn (): Company => $this->lead());
        $brands = array_combine($leads->pluck('domain')->all(), [
            'Globex Corporation', // not on the site
            'A', // on the site, too short
            trim(str_repeat('Acme Soft builds payment apps for banks. ', 3)), // on the site, longer than 80 characters
            'Acme Soft +371 2000 1234', // on the site, a phone number
            'Acme Soft sales@acme.lv', // on the site, an email address
        ]);
        $site = Http::response('<html><body><p>'.str_repeat('Acme Soft builds payment apps for banks. ', 8)
            .'Call Acme Soft +371 2000 1234 or write to Acme Soft sales@acme.lv.</p></body></html>', 200, ['Content-Type' => 'text/html']);
        Http::fake(function (Request $r) use ($brands, $site) {
            if (str_ends_with($r->url(), '/outreach/facts')) {
                return Http::response([
                    'what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => ['Offices in Riga and Vilnius.'],
                    'enough' => true, 'brand_name' => $brands[$r['domain']], 'model' => 'qwen3.6',
                ]);
            }

            return str_ends_with($r->url(), '/outreach/hook') ? $this->goodHook() : $site;
        });

        $this->assertSame(5, app(FactsStep::class)->run(20, Carbon::now())['ok']);
        $leads->each(fn (Company $l) => $this->assertSame('', $l->fresh()->facts['brand_name'], $brands[$l->domain]));

        $this->assertSame(5, app(DraftStep::class)->run(20, Carbon::now())['drafted']);
        $subjects = Message::query()->whereIn('contact_id', Contact::query()->whereIn('company_id', $leads->pluck('id'))->select('id'))
            ->where('sequence_step', 1)->pluck('subject')->unique()->values()->all();
        $this->assertSame(['A software development centre for Acme Soft in Khorezm, Uzbekistan'], $subjects);
        $this->assertCount(5, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/outreach/hook') && $r['company'] === 'Acme Soft'));
    }

    /**
     * Runs the facts step for one lead per case and returns the stored brand name per domain.
     *
     * @param  array<int, array{0: string, 1: string, 2: string, 3: string, 4: bool}>  $cases  [CRM name, domain, site text, the node's brand, enough facts]
     * @return array<string, string>
     */
    private function storedBrands(array $cases): array
    {
        $byDomain = [];
        foreach ($cases as [$name, $domain, $site, $brand, $enough]) {
            $this->lead(['name' => $name, 'domain' => $domain]);
            $byDomain[$domain] = [$site, $brand, $enough];
        }
        Http::fake(function (Request $r) use ($byDomain) {
            if (str_ends_with($r->url(), '/outreach/facts')) {
                [, $brand, $enough] = $byDomain[$r['domain']];

                return Http::response(['what_they_do' => 'The company builds software.', 'facts' => [], 'enough' => $enough, 'brand_name' => $brand, 'model' => 'qwen3.6']);
            }
            $site = $byDomain[(string) parse_url($r->url(), PHP_URL_HOST)][0] ?? null;

            return $site === null ? Http::response('', 404) : Http::response(
                '<html><body><p>'.str_repeat($site.' ', (int) ceil(240 / mb_strlen($site))).'</p></body></html>', 200, ['Content-Type' => 'text/html'],
            );
        });

        app(FactsStep::class)->run(50, Carbon::now());

        return Company::query()->whereIn('domain', array_keys($byDomain))->get()
            ->mapWithKeys(fn (Company $c): array => [$c->domain => $c->facts['brand_name']])->sortKeys()->all();
    }

    public function test_only_a_brand_name_anchored_to_this_lead_is_stored_as_the_site_spells_it(): void
    {
        $stored = $this->storedBrands([
            // kept: the domain carries the brand
            ['ФордэКонсалтинг', 'fortegroup.com', 'Forte Group designs, builds and operates enterprise software.', 'Forte Group', true],
            ['Эксадел', 'exadel.com', 'Exadel provides digital engineering services to enterprises.', 'Exadel', true],
            // kept in the site's spelling, not the model's
            ['Эксадел', 'exadel.io', 'Exadel provides digital engineering services to enterprises.', 'exadel', true],
            ['СофтТеко', 'softteco.com', 'SoftTeco provides custom software development and IT consulting.', 'SoftTeco', true],
            ['FunPlus', 'funplus.com', 'FunPlus develops and publishes mobile games for players worldwide.', 'FunPlus', true],
            // kept: the whole CRM name (legal forms dropped) contains the brand, or the brand contains it
            ['Точные решения', 'trbel.by', 'Точные решения разрабатывает веб- и мобильные приложения на заказ.', 'Точные решения', true],
            ['ООО «Точные решения»', 'tr-soft.test', 'Точные решения разрабатывает веб- и мобильные приложения на заказ.', 'Точные решения', true],
            ['Arvento Mobile Systems', 'amsys.test', 'Arvento provides fleet telematics and vehicle tracking solutions.', 'Arvento', true],
            ['SmartSoC Solutions Pvt Ltd', 'ssoc.test', 'SmartSoC Solutions designs semiconductor chips and embedded software.', 'SmartSoC Solutions', true],
            ['Kron Technologies', 'kt-group.test', 'Kron builds privileged access management software for enterprises.', 'Kron', true],
            ['Exadel LLC', 'exd.test', 'Exadel Software provides digital engineering services to enterprises.', 'Exadel Software', true],
            // dropped: a generic heading or a short word that only starts like the domain or the CRM name
            ['SoftServe', 'softserve.com', 'Software Development Services. SoftServe builds software for banks.', 'Software Development Services', true],
            ['Itransition', 'itransition.com', 'IT services and consulting. Itransition builds software for banks.', 'IT', true],
            ['CloudXYZ Ltd', 'cloudxyz.io', 'Cloud Solutions for business. CloudXYZ builds software for banks.', 'Cloud Solutions', true],
            ['Digital Craft LLC', 'digitalcraft.test', 'Digital Transformation Services. Digital Craft builds software for banks.', 'Digital Transformation Services', true],
            // dropped: a Chinese brand anchors to neither the Latin CRM name nor the domain
            ['Huolala', 'huolala.cn', '货拉拉 provides logistics, moving and errand services in many cities of China.', '货拉拉', true],
            // dropped: a later word of the CRM name, or a brand of generic words only (a navigation item)
            ['SaM Solutions', 'sam-sol.test', 'Solutions for banks. SaM Solutions builds software for banks.', 'Solutions', true],
            ['Arvento Mobile Systems', 'arv-sys.test', 'Mobile Systems. Arvento provides fleet telematics solutions.', 'Mobile Systems', true],
            ['Software Mind', 'softwaremind.com', 'Software for banks. Software Mind builds software for banks.', 'Software', true],
            // dropped: a partner, a slogan, a page heading and a parked page's registrar are not this lead
            ['Эксадел', 'exadel.by', 'Exadel builds software for banks. Exadel is a Microsoft Gold Partner.', 'Microsoft', true],
            ['Acme Soft', 'acmesoft.test', 'Engineering Tomorrow Together. Acme Soft builds payment apps for banks.', 'Engineering Tomorrow Together', true],
            ['Acme Soft', 'acme-heading.test', 'Digital Transformation Services. Acme Soft builds payment apps for banks.', 'Digital Transformation Services', true],
            ['Acme Soft', 'acme-parked.test', 'This domain may be for sale. GoDaddy can help you buy this domain today.', 'GoDaddy', true],
            ['BilgeAdam Teknoloji', 'bilgeadam.com', 'BGTS is a software and technology services company for banks.', 'BGTS', true],
            // dropped: a banned word, though anchored to the lead
            ['Uzbek Soft', 'uzbeksoft.test', 'Uzbek Soft Leaders builds payment apps for banks and insurers.', 'Uzbek Soft Leaders', true],
            // dropped: not shaped like a name (more than five words, other characters)
            ['Forte Group', 'fortegroup.net', 'Forte Group Software Development Services Company Limited builds software.', 'Forte Group Software Development Services Company', true],
            ['Forte Group', 'fortegroup.org', 'Welcome to Forte Group! Forte Group builds software for banks.', 'Forte Group!', true],
            // dropped: thin facts
            ['Эксадел', 'exadel.de', 'Exadel provides digital engineering services to enterprises.', 'Exadel', false],
        ]);

        $this->assertSame([
            'acme-heading.test' => '', 'acme-parked.test' => '', 'acmesoft.test' => '', 'amsys.test' => 'Arvento', 'arv-sys.test' => '',
            'bilgeadam.com' => '', 'cloudxyz.io' => '', 'digitalcraft.test' => '', 'exadel.by' => '', 'exadel.com' => 'Exadel',
            'exadel.de' => '', 'exadel.io' => 'Exadel', 'exd.test' => 'Exadel Software', 'fortegroup.com' => 'Forte Group',
            'fortegroup.net' => '', 'fortegroup.org' => '', 'funplus.com' => 'FunPlus', 'huolala.cn' => '', 'itransition.com' => '',
            'kt-group.test' => 'Kron', 'sam-sol.test' => '', 'softserve.com' => '', 'softteco.com' => 'SoftTeco',
            'softwaremind.com' => '', 'ssoc.test' => 'SmartSoC Solutions',
            'tr-soft.test' => 'Точные решения', 'trbel.by' => 'Точные решения', 'uzbeksoft.test' => '',
        ], $stored);
    }

    public function test_the_draft_time_recheck_uses_the_same_anchor_rule(): void
    {
        // [brand, CRM name, domain, usable]: facts stored before the rule are checked again when the letter is written.
        $cases = [
            ['Forte Group', 'ФордэКонсалтинг', 'fortegroup.com', true],
            ['Exadel', 'Эксадел', 'www.exadel.com', true],
            ['Точные решения', 'ООО Точные решения', 'trbel.by', true],
            ['SmartSoC Solutions', 'SmartSoC Solutions Pvt. Ltd.', 'ssoc.test', true],
            ['Exadel Software', 'Exadel, Inc.', 'exd.test', true],
            ['Software Development Services', 'SoftServe', 'softserve.com', false],
            ['IT', 'Itransition', 'itransition.com', false],
            ['Cloud Solutions', 'CloudXYZ Ltd', 'cloudxyz.io', false],
            ['Digital Transformation Services', 'Digital Craft LLC', 'digitalcraft.test', false],
            ['Forte', 'ФордэКонсалтинг', 'fortegrp.com', true], // the domain label starts with the whole brand
            ['Forte Group', 'ФордэКонсалтинг', 'fortegrp.com', false], // neither is a prefix of the other
            ['SAP', 'SAP', 'sap.com', false], // the brand needs at least 4 characters
            // CRM anchor: whole words, from the first word of both (legal forms dropped on both sides)
            ['Forte', 'Forte Group', 'fg.test', true],
            ['SaM Solutions', 'SaM Solutions', 'sams.test', true],
            ['Exadel Inc', 'Exadel', 'exd.test', true],
            ['Точные решения', 'Точные решения', 'trbel.by', true],
            ['Solutions', 'SaM Solutions', 'sams.test', false],
            ['Solutions', 'SmartSoC Solutions Pvt Ltd', 'ssoc.test', false],
            ['Group', 'Forte Group', 'fg.test', false],
            ['Systems', 'Arvento Mobile Systems', 'amsys.test', false],
            ['Mobile Systems', 'Arvento Mobile Systems', 'amsys.test', false],
            ['Technologies', 'Kron Technologies', 'kt-group.test', false],
            ['Craft', 'Digital Craft LLC', 'dc.test', false],
            ['Teco', 'SoftTeco', 'softteco.com', false],
            ['Forte Gr', 'Forte Group', 'fg.test', false], // "gr" is not the word "group"
            // generic: every word on the generic list, whichever anchor holds
            ['Software', 'Acme Software', 'softwaremind.com', false],
            ['Cloud Solutions', 'Cloud Solutions Ltd', 'cloudsolutions.io', false],
            ['Digital Services', 'Digital Services', 'digitalservices.test', false],
            ['Технологии Групп', 'Технологии Групп', 'tg.test', true], // "групп" is not "группа"
            ['Группа Компания', 'Группа Компания', 'gk.test', false],
            ['XB Software', 'ИксБи Софтваре', 'xbsoftware.com', true],
            // generic words compare with ı folded to i: an all-caps YAZILIM lowercases to "yazilim"
            ['YAZILIM', 'Acme Yazılım', 'yazilim.com.tr', false],
            ['Yazılım Bilişim', 'Acme Yazılım', 'yazilimbilisim.com.tr', false],
            ['Logo Yazılım', 'Logo Yazılım A.Ş.', 'logo.com.tr', true],
            // the 12 brand names eval r3 kept (the eval's domains are not in the repo: the brands' own are assumed)
            ['Forte Group', 'ФордэКонсалтинг', 'fortegroup.com', true],
            ['Exadel', 'Эксадел', 'exadel.com', true],
            ['SaM Solutions', 'САМСОЛЮШНС', 'sam-solutions.com', true],
            ['XB Software', 'ИксБи Софтваре', 'xbsoftware.com', true],
            ['SoftTeco', 'СофтТеко', 'softteco.com', true],
            ['TravelLine', 'ТРЭВЕЛ ЛАЙН СИСТЕМС', 'travelline.ru', true],
            ['LeverX', 'Леверекс Интернешнл', 'leverx.com', true],
            ['IntexSoft', 'ИнтэксСофт', 'intexsoft.com', true],
            ['SmartSoC Solutions', 'SmartSoC Solutions Pvt Ltd', 'smartsocsolutions.test', true],
            ['Oredata', 'OREDATA', 'oredata.com', true],
            ['Arvento', 'Arvento Mobile Systems', 'arvento.com', true],
            ['Kron', 'Kron Technologies', 'krontech.com', true],
        ];

        foreach ($cases as [$brand, $crm, $domain, $usable]) {
            $this->assertSame($usable, BrandName::usable($brand, $crm, $domain), "{$brand} / {$crm} / {$domain}");
        }
    }

    public function test_a_stored_brand_name_not_anchored_to_the_lead_does_not_name_the_letter(): void
    {
        // Facts stored before the anchor rule may still hold a partner's name: the letter uses the CRM name.
        $lead = $this->withFacts($this->lead());
        $lead->forceFill(['facts' => ['brand_name' => 'Microsoft'] + $lead->facts])->save();
        Http::fake(['node.test/outreach/hook' => $this->goodHook()]);

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['drafted']);

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/outreach/hook') && $r['company'] === 'Acme Soft');
        $this->assertSame(
            'A software development centre for Acme Soft in Khorezm, Uzbekistan',
            Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->where('sequence_step', 1)->value('subject'),
        );
    }

    public function test_the_city_is_neither_sent_to_the_node_nor_a_fact_of_the_checks(): void
    {
        $lead = $this->withFacts($this->lead(['region_city' => 'Riga 42']));
        // 42 appears only in the city: it is not a fact the sentence may use.
        Http::fake(['node.test/outreach/hook' => Http::response([
            'ok' => true, 'sentence' => str_replace('builds payment apps', 'has 42 engineers who build payment apps', self::HOOK), 'problems' => [],
        ])]);

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['retry']);

        $this->assertStringContainsString('number_not_in_facts:42', (string) $lead->fresh()->pipeline_error);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/outreach/hook')
            && array_key_exists('city', $r->data()) && $r['city'] === null);
    }

    public function test_digits_of_the_letter_name_are_not_invented_numbers(): void
    {
        // "Code51" has to open the sentence, so its 51 is a known number, not number_not_in_facts.
        $lead = $this->withFacts($this->lead(['name' => 'Code51']));
        Http::fake(['node.test/outreach/hook' => Http::response([
            'ok' => true, 'sentence' => str_replace('Acme Soft', 'Code51', self::HOOK), 'problems' => [],
        ])]);

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['drafted']);
        $this->assertNull($lead->fresh()->pipeline_error);
    }

    public function test_a_down_node_leaves_facts_untouched(): void
    {
        $lead = $this->lead();
        Http::fake([
            'https://'.$lead->domain.'/' => $this->sitePage(),
            'node.test/*' => Http::failedConnection('refused'),
        ]);

        $this->expectException(AiNodeUnavailable::class);
        try {
            app(FactsStep::class)->run(20, Carbon::now());
        } finally {
            $this->assertNull($lead->fresh()->facts);
            $this->assertCount(0, $this->audits($lead, 'company.facts_extracted'));
        }
    }

    public function test_a_facts_refusal_leaves_a_trace(): void
    {
        $lead = $this->lead();
        Log::spy();
        Http::fake([
            'node.test/*' => Http::response(self::REFUSED, 422),
            'https://'.$lead->domain.'/' => $this->sitePage(),
        ]);

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame($this->factsCounts(['thin' => 1]), $counts);
        $fresh = $lead->fresh();
        $this->assertSame('thin', $fresh->facts['status']);
        $this->assertStringStartsWith('facts: node_rejected: HTTP 422', (string) $fresh->pipeline_error);
        $this->assertLessThanOrEqual(mb_strlen('facts: node_rejected: ') + 120, mb_strlen((string) $fresh->pipeline_error));
        $audit = $this->audits($lead, 'company.facts_extracted');
        $this->assertCount(1, $audit);
        $this->assertTrue($audit[0]->payload_json['rejected']);
        $this->assertSame('thin', $audit[0]->payload_json['status']);
        Log::shouldHaveReceived('warning')->with('outreach.pipeline.facts_rejected', Mockery::on(
            static fn (array $context): bool => ($context['company'] ?? null) === $lead->id,
        ))->once();
    }

    public function test_five_facts_refusals_in_a_row_stop_the_run(): void
    {
        $leads = collect(range(1, 6))->map(fn (): Company => $this->lead());
        Http::fake([
            'node.test/*' => Http::response(self::REFUSED, 422),
            '*' => $this->sitePage(),
        ]);

        try {
            app(FactsStep::class)->run(20, Carbon::now());
            $this->fail('Five refusals in a row must stop the run.');
        } catch (AiNodeUnavailable $e) {
            $this->assertSame('the AI-node rejected 5 requests in a row — check the node/contract', $e->getMessage());
        }

        $this->assertCount(5, Http::recorded(static fn (Request $r): bool => str_contains($r->url(), 'node.test')));
        // Four refusals were recorded per lead; the fifth lead and the sixth are untouched.
        $this->assertSame(4, $leads->filter(fn (Company $l): bool => $l->fresh()->facts !== null)->count());
        $this->assertFalse(app(PipelineHealth::class)->get()['ok']);
    }

    public function test_an_unreachable_site_stores_no_facts_and_is_read_again_later(): void
    {
        $lead = $this->lead();
        Http::fake(['*' => Http::failedConnection('cURL error 6: Could not resolve host')]);

        $this->assertSame($this->factsCounts(['unreachable' => 1]), app(FactsStep::class)->run(20, Carbon::now()));

        $fresh = $lead->fresh();
        $this->assertNull($fresh->facts);
        $this->assertStringStartsWith('facts: site_unreachable:', (string) $fresh->pipeline_error);
        $this->assertSame(1, $fresh->pipeline_errors);
        $this->assertSame(0, $fresh->pipeline_attempts);
        $this->assertNotNull($fresh->pipeline_tried_at);
        $this->assertTrue(app(PipelineQueries::class)->toFacts()->whereKey($lead->id)->exists());
        $this->assertCount(1, $this->audits($lead, 'pipeline.failed'));
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'node.test'));
    }

    public function test_three_unreachable_sites_and_an_unreachable_canary_stop_the_step_touching_no_lead(): void
    {
        // The server cannot reach sites (egress or DNS down), the canary neither: stop, and leave every lead alone.
        config(['outreach.pipeline.canary_domain' => 'canary.test']);
        $leads = collect(range(1, 4))->map(fn (): Company => $this->lead());
        Log::spy();
        Http::fake(['*' => Http::failedConnection('cURL error 6: Could not resolve host')]);

        $this->assertSame($this->factsCounts(['unreachable' => 3]), app(FactsStep::class)->run(20, Carbon::now()));

        foreach ($leads as $lead) {
            $fresh = $lead->fresh();
            $this->assertNull($fresh->pipeline_tried_at);
            $this->assertNull($fresh->pipeline_error);
            $this->assertSame(0, $fresh->pipeline_errors);
            $this->assertNull($fresh->facts);
            $this->assertCount(0, $this->audits($lead, 'pipeline.failed'));
        }
        $this->assertStringContainsString('3 times in a row', (string) app(PipelineHealth::class)->run()['sites_unreachable']);
        Log::shouldHaveReceived('warning')->with('outreach.pipeline.sites_unreachable', Mockery::any())->once();
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'canary.test'))); // https + www, once
    }

    /** Leads whose domain does not resolve (NXDOMAIN); every other host resolves to a public address. */
    /** @param  (Closure(): PromiseInterface)|null  $canary  the canary's answer; a page with text by default */
    private function deadDomains(int $count, ?Closure $canary = null): Collection
    {
        $canary ??= fn (): PromiseInterface => $this->sitePage();
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return str_contains($host, 'dead-') ? [] : ['93.184.216.34'];
            }
        });
        config(['outreach.pipeline.canary_domain' => 'canary.test']);
        Http::fake(fn (Request $r) => str_contains($r->url(), 'canary.test') ? $canary() : Http::response('', 404));

        return collect(range(1, $count))->map(fn (): Company => $this->lead(['domain' => 'dead-'.uniqid().'.test']));
    }

    private function canaryReads(): int
    {
        return Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'canary.test'))->count();
    }

    public function test_dead_domains_are_counted_when_the_canary_answers_and_parked_on_the_third_run(): void
    {
        // The server reaches the internet (the canary answers): three dead domains in a row are the leads' own.
        $leads = $this->deadDomains(3);

        foreach ([1, 2, 3] as $run) {
            $counts = app(FactsStep::class)->run(20, Carbon::now());

            $this->assertSame(3, $counts['unreachable'], "run {$run}");
            $this->assertSame($run === 3 ? 3 : 0, $counts['parked'], "run {$run}");
            $this->assertSame([$run, $run, $run], $leads->map(fn (Company $l): int => $l->fresh()->pipeline_errors)->all(), "run {$run}");
            $this->assertSame($run, $this->canaryReads(), "run {$run}: the canary is read once per run");
        }
        $leads->each(fn (Company $l) => $this->assertNotNull($l->fresh()->pipeline_parked_at));
        $this->assertStringStartsWith('facts: site_unreachable: dns:', (string) $leads[0]->fresh()->pipeline_error);
        $this->assertNull(app(PipelineHealth::class)->run()['sites_unreachable'] ?? null); // no false alarm
    }

    public function test_a_canary_that_gives_no_page_text_is_not_answering(): void
    {
        // Only a read that returns page text proves the server reaches websites: a 404 or a non-HTML answer does not.
        $answers = [
            'HTTP 404' => fn (): PromiseInterface => Http::response('not found', 404),
            'not html' => fn (): PromiseInterface => Http::response('%PDF', 200, ['Content-Type' => 'application/pdf']),
            'no text' => fn (): PromiseInterface => Http::response('<html><body><script>x()</script></body></html>', 200, ['Content-Type' => 'text/html']),
        ];
        foreach ($answers as $case => $answer) {
            Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
            $leads = $this->deadDomains(3, $answer);

            $this->assertSame(3, app(FactsStep::class)->run(20, Carbon::now())['unreachable'], $case);

            $this->assertUntouched($leads->all());
            $this->assertNotNull(app(PipelineHealth::class)->run()['sites_unreachable'] ?? null, $case);
        }
    }

    public function test_a_short_canary_page_is_answering(): void
    {
        // example.com's page is shorter than a company page must be (MIN_TEXT): any page text counts for the canary.
        $leads = $this->deadDomains(3, fn (): PromiseInterface => Http::response(
            '<html><body><h1>Example Domain</h1><p>This domain is for use in documentation examples.</p></body></html>',
            200, ['Content-Type' => 'text/html'],
        ));

        app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame([1, 1, 1], $leads->map(fn (Company $l): int => $l->fresh()->pipeline_errors)->all());
    }

    public function test_a_malformed_canary_setting_is_not_answering_and_makes_no_request(): void
    {
        $settings = ['https://canary.test/', 'canary.test:8080', '', 'not a host'];
        Log::spy();
        foreach ($settings as $setting) {
            Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
            $leads = $this->deadDomains(3);
            config(['outreach.pipeline.canary_domain' => $setting]);

            app(FactsStep::class)->run(20, Carbon::now());

            $this->assertUntouched($leads->all());
            $this->assertSame(0, $this->canaryReads(), var_export($setting, true));
        }
        Log::shouldHaveReceived('warning')->with('outreach.pipeline.canary_invalid', Mockery::any())->times(count($settings));
    }

    public function test_the_canary_is_read_at_most_once_per_run(): void
    {
        $leads = $this->deadDomains(7);

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame(7, $counts['unreachable']);
        $this->assertSame(1, $this->canaryReads());
        $this->assertSame(array_fill(0, 7, 1), $leads->map(fn (Company $l): int => $l->fresh()->pipeline_errors)->all());
    }

    public function test_a_readable_site_ends_the_unreachable_streak(): void
    {
        $domains = collect([50, 40, 30, 20, 10])->map(fn (int $icp): string => $this->lead(['icp_score' => $icp])->domain)->all();
        $answering = $domains[2];
        Http::fake(fn (Request $r) => str_contains($r->url(), $answering) ? Http::response('', 404) : Http::failedConnection('refused'));

        $this->assertSame($this->factsCounts(['unreachable' => 4, 'no_site' => 1]), app(FactsStep::class)->run(20, Carbon::now()));

        // The readable site shows the network works: the two before it are counted then, the two after at the end.
        $errors = Company::query()->whereIn('domain', $domains)->orderByDesc('icp_score')->pluck('pipeline_errors')->all();
        $this->assertSame([1, 1, 0, 1, 1], $errors);
    }

    public function test_a_db_error_while_counting_a_held_lead_is_not_taken_for_the_next_leads_error(): void
    {
        // The held lead's counter cannot take one more (smallint): counting it fails with a DB error.
        $held = $this->lead(['icp_score' => 90]);
        $held->forceFill(['pipeline_errors' => 32767])->save();
        $next = $this->lead(['icp_score' => 10]);
        Exceptions::fake();
        Http::fake(function (Request $r) use ($held) {
            if (str_contains($r->url(), $held->domain)) {
                return Http::failedConnection('refused');
            }

            return str_ends_with($r->url(), '/outreach/facts')
                ? Http::response(['what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => [], 'enough' => true, 'model' => 'qwen3.6'])
                : $this->sitePage();
        });

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame($this->factsCounts(['ok' => 1, 'unreachable' => 1]), $counts);
        $fresh = $next->fresh();
        $this->assertSame('ok', $fresh->facts['status']);
        $this->assertNull($fresh->pipeline_error);
        $this->assertSame(0, $fresh->pipeline_errors);
        $this->assertCount(0, $this->audits($next, 'pipeline.failed'));
        Exceptions::assertReported(QueryException::class);
    }

    public function test_three_errors_in_a_row_stop_the_step_without_counting_them(): void
    {
        // A bug that fails every lead is not the leads' fault: stop, and do not use up their errors.
        $leads = collect([40, 30, 20, 10])->map(fn (int $icp): Company => $this->withFacts($this->lead(['icp_score' => $icp])));
        Log::spy();
        Exceptions::fake();
        Http::fake(fn () => throw new RuntimeException('column "x" does not exist'));

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(3, $counts['failed']);
        $this->assertSame(0, $counts['parked']);
        $fresh = $leads->map(fn (Company $l): Company => $l->fresh());
        $this->assertSame([0, 0, 0, 0], $fresh->map(fn (Company $l): int => $l->pipeline_errors)->all());
        $this->assertSame([true, true, true, false], $fresh->map(fn (Company $l): bool => $l->pipeline_tried_at !== null)->all());
        $this->assertStringContainsString('RuntimeException', (string) app(PipelineHealth::class)->run()['systemic_error']);
        $this->assertFalse($this->audits($leads[0], 'pipeline.failed')[0]->payload_json['counted']);
        Log::shouldHaveReceived('warning')->with('outreach.pipeline.systemic_error', Mockery::any())->once();
    }

    public function test_errors_that_are_not_in_a_row_are_counted(): void
    {
        $failing = $this->withFacts($this->lead(['icp_score' => 90]));
        $this->withFacts($this->lead(['icp_score' => 10]));
        Exceptions::fake();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('deadlock detected');
            }

            return $this->goodHook();
        });

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['drafted']);
        $this->assertSame(1, $failing->fresh()->pipeline_errors);
        $this->assertSame('draft: error: RuntimeException: deadlock detected', $failing->fresh()->pipeline_error);
    }

    public function test_facts_keep_the_domain_read_and_a_corrected_domain_is_read_again(): void
    {
        $queries = app(PipelineQueries::class);
        $stale = $this->withFacts($this->lead(), 'no_site');
        $stale->forceFill(['facts' => ['domain' => 'old-'.$stale->domain] + $stale->facts])->save();
        $legacy = $this->withFacts($this->lead(), 'thin');
        $legacy->forceFill(['facts' => array_diff_key($legacy->facts, ['domain' => true])])->save(); // stored before facts.domain
        $current = $this->withFacts($this->lead(), 'no_site');
        $current->forceFill(['facts' => ['domain' => $current->domain] + $current->facts])->save();
        $okElsewhere = $this->withFacts($this->lead());
        $okElsewhere->forceFill(['facts' => ['domain' => 'old-'.$okElsewhere->domain] + $okElsewhere->facts])->save();

        $toFacts = $queries->toFacts()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$stale->id, $legacy->id], $toFacts);
        // A lead whose facts are to be read again is not drafted from the old ones meanwhile.
        $this->assertEqualsCanonicalizing([$current->id, $okElsewhere->id], $queries->toDraft()->pluck('id')->all());

        Http::fake([
            'node.test/outreach/facts' => Http::response(['what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => [], 'enough' => true, 'model' => 'qwen3.6']),
            '*' => $this->sitePage(),
        ]);
        $this->assertSame($this->factsCounts(['ok' => 2]), app(FactsStep::class)->run(20, Carbon::now()));

        $this->assertSame($stale->domain, $stale->fresh()->facts['domain']);
        $this->assertSame('ok', $legacy->fresh()->facts['status']);
        $this->assertSame(0, $queries->toFacts()->count());
    }

    public function test_a_lead_whose_facts_throw_is_recorded_and_the_next_lead_is_still_read(): void
    {
        $first = $this->lead(['icp_score' => 90]);
        $second = $this->lead(['icp_score' => 10]);
        Exceptions::fake();
        Http::fake(function (Request $r) use ($first) {
            if (str_ends_with($r->url(), '/outreach/facts')) {
                if ($r['domain'] === $first->domain) {
                    throw new RuntimeException('boom');
                }

                return Http::response(['what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => [], 'enough' => true, 'model' => 'qwen3.6']);
            }

            return $this->sitePage();
        });

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['ok']);
        $fresh = $first->fresh();
        $this->assertNull($fresh->facts);
        $this->assertSame('facts: error: RuntimeException: boom', $fresh->pipeline_error);
        $this->assertSame(1, $fresh->pipeline_errors);
        $this->assertSame(0, $fresh->pipeline_attempts); // a hook attempt is not used up by an error
        $this->assertNotNull($fresh->pipeline_tried_at);
        $this->assertNull($fresh->pipeline_parked_at);
        $failed = $this->audits($first, 'pipeline.failed');
        $this->assertCount(1, $failed);
        $this->assertEquals(['step' => 'facts', 'error' => 'facts: error: RuntimeException: boom', 'errors' => 1, 'counted' => true, 'parked' => false], $failed[0]->payload_json);
        $this->assertSame('ok', $second->fresh()->facts['status']);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_lead_whose_draft_throws_is_recorded_and_parked_at_the_error_limit(): void
    {
        $first = $this->withFacts($this->lead(['icp_score' => 90]));
        $second = $this->withFacts($this->lead(['icp_score' => 10]));
        Exceptions::fake();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('boom');
            }

            return $this->goodHook();
        });

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['drafted']);
        $this->assertSame('draft: error: RuntimeException: boom', $first->fresh()->pipeline_error);
        $this->assertSame(1, $first->fresh()->pipeline_errors);
        $this->assertSame(0, $first->fresh()->pipeline_attempts);
        $this->assertNotNull($first->fresh()->pipeline_tried_at);
        $this->assertCount(1, $this->seriesOf($second));
        $this->assertNull($second->fresh()->pipeline_tried_at);

        // The third error in a row parks the lead for a person, audited like every other park.
        $first->forceFill(['pipeline_errors' => 2])->save();
        $calls = 0;
        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['parked']);
        $this->assertNotNull($first->fresh()->pipeline_parked_at);
        $this->assertSame('draft: error: RuntimeException: boom', $this->audits($first, 'pipeline.parked')[0]->payload_json['reason']);
        $this->assertTrue($this->audits($first, 'pipeline.failed')->contains(fn (AuditEntry $a): bool => $a->payload_json['parked'] === true));
    }

    /** The node answers /health (it is up) and fails /outreach/facts for the leads whose domain is in $failing. */
    private function nodeFailingFor(array $failing): void
    {
        Http::fake(function (Request $r) use ($failing) {
            if (str_ends_with($r->url(), '/health')) {
                return Http::response(['status' => 'ok', 'llm' => ['llm' => true, 'ready' => true]]);
            }
            if (str_ends_with($r->url(), '/outreach/facts')) {
                return in_array($r['domain'], $failing, true)
                    ? Http::response('upstream timeout', 500)
                    : Http::response(['what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => [], 'enough' => true, 'model' => 'qwen3.6']);
            }
            if (str_ends_with($r->url(), '/outreach/hook')) {
                return Http::response('upstream timeout', 500);
            }

            return $this->sitePage();
        });
    }

    /** @param  array<int, Company>  $leads */
    private function assertUntouched(array $leads): void
    {
        foreach ($leads as $lead) {
            $fresh = $lead->fresh();
            $this->assertNull($fresh->pipeline_tried_at, $lead->domain);
            $this->assertNull($fresh->pipeline_error, $lead->domain);
            $this->assertSame(0, $fresh->pipeline_errors, $lead->domain);
            $this->assertSame(0, $fresh->pipeline_attempts, $lead->domain);
            $this->assertCount(0, $this->audits($lead, 'pipeline.failed'), $lead->domain);
        }
    }

    public function test_a_down_node_touches_no_lead_and_stops_the_run(): void
    {
        // The node on the owner's PC is off at night: that must not reorder or mark the best leads.
        $a = $this->lead(['icp_score' => 90]);
        $b = $this->lead(['icp_score' => 10]);
        Http::fake([
            'node.test/*' => Http::failedConnection('refused'),
            '*' => $this->sitePage(),
        ]);

        try {
            app(FactsStep::class)->run(20, Carbon::now());
            $this->fail('A down node must stop the run.');
        } catch (AiNodeUnavailable) {
            // expected
        }

        $this->assertUntouched([$a, $b]);
        $this->assertNull($a->fresh()->facts);
        $this->assertFalse(app(PipelineHealth::class)->get()['ok']);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'http://node.test/health');
    }

    public function test_a_node_failure_of_one_lead_rotates_it_and_the_run_goes_on(): void
    {
        // The node is up (/health answers), but this lead's request failed: the lead's own problem.
        $a = $this->lead(['icp_score' => 90]);
        $b = $this->lead(['icp_score' => 10]);
        $this->nodeFailingFor([$a->domain]);

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['ok']);
        $fresh = $a->fresh();
        $this->assertNull($fresh->facts);
        $this->assertNotNull($fresh->pipeline_tried_at);
        $this->assertSame(1, $fresh->pipeline_errors);
        $this->assertStringStartsWith('facts: node: HTTP 500', (string) $fresh->pipeline_error);
        $this->assertCount(1, $this->audits($a, 'pipeline.failed'));
        $this->assertSame('ok', $b->fresh()->facts['status']);
        $this->assertTrue(app(PipelineHealth::class)->get()['ok']); // /health answered: the node is up
    }

    public function test_a_second_node_failure_in_a_run_stops_it_without_touching_that_lead(): void
    {
        $a = $this->lead(['icp_score' => 90]);
        $b = $this->lead(['icp_score' => 50]);
        $c = $this->lead(['icp_score' => 10]);
        $this->nodeFailingFor([$a->domain, $b->domain]);

        try {
            app(FactsStep::class)->run(20, Carbon::now());
            $this->fail('The second node failure must stop the run.');
        } catch (AiNodeUnavailable) {
            // expected
        }

        $this->assertSame(1, $a->fresh()->pipeline_errors);
        $this->assertUntouched([$b, $c]);
        $this->assertNull($c->fresh()->facts);
    }

    public function test_the_one_lead_node_failure_is_counted_across_the_steps_of_a_run(): void
    {
        $factsLead = $this->lead(['icp_score' => 90]);
        $draftLead = $this->withFacts($this->lead(['icp_score' => 10]));
        $this->nodeFailingFor([$factsLead->domain]);
        $check = app(NodeOutageCheck::class); // one per pipeline run, shared by both steps

        app(FactsStep::class)->run(20, Carbon::now(), $check);
        try {
            app(DraftStep::class)->run(20, Carbon::now(), $check);
            $this->fail('The run already had its one lead node failure.');
        } catch (AiNodeUnavailable) {
            // expected
        }

        $this->assertSame(1, $factsLead->fresh()->pipeline_errors);
        $this->assertUntouched([$draftLead]);
    }

    public function test_draft_uses_the_ai_sentence_and_creates_three_local_ai_drafts(): void
    {
        $lead = $this->withFacts($this->lead());
        Http::fake(['node.test/outreach/hook' => $this->goodHook()]);

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['drafted']);
        $messages = Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->orderBy('sequence_step')->get();
        $this->assertCount(3, $messages);
        $this->assertSame(['local_ai'], $messages->pluck('drafted_by')->unique()->values()->all());
        $this->assertSame([Message::DRAFT], $messages->pluck('status')->unique()->values()->all());
        $this->assertStringContainsString(self::HOOK.' That is why', $messages[0]->body);
        $this->assertStringStartsWith('Dear Jane Doe,', $messages[0]->body);
        $this->assertSame('A software development centre for Acme Soft in Khorezm, Uzbekistan', $messages[0]->subject);
        $this->assertSame(Stage::AWAITING_APPROVAL, $lead->fresh()->stage);
        $audit = $this->audits($lead, 'pipeline.drafted');
        $this->assertCount(1, $audit);
        $this->assertSame('ai', $audit[0]->payload_json['hook']);
    }

    public function test_a_rejected_sentence_is_retried_then_replaced_by_the_fallback(): void
    {
        $lead = $this->withFacts($this->lead());
        // The node says ok, but the server's own check finds a banned word: never trust the node.
        Http::fake(['node.test/outreach/hook' => Http::response(['ok' => true, 'sentence' => str_replace('banks', 'banks in Uzbekistan', self::HOOK), 'problems' => []])]);
        $step = app(DraftStep::class);

        $this->assertSame(1, $step->run(20, Carbon::now())['retry']);
        $this->assertSame(1, $step->run(20, Carbon::now())['retry']);
        $this->assertSame(2, $lead->fresh()->pipeline_attempts);
        $this->assertSame(0, $lead->fresh()->pipeline_errors); // rejected sentences are hook attempts, not errors
        $this->assertStringContainsString('banned:place', $lead->fresh()->pipeline_error);

        $this->assertSame(1, $step->run(20, Carbon::now())['fallback']);
        $body = Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->where('sequence_step', 1)->value('body');
        $this->assertStringContainsString('Acme Soft came to our attention as a company working in software development.', $body);
        $this->assertSame(0, $lead->fresh()->pipeline_attempts);

        $rejected = $this->audits($lead, 'pipeline.hook_rejected');
        $this->assertCount(3, $rejected);
        $this->assertSame([1, 2, 3], $rejected->map(fn (AuditEntry $a): int => $a->payload_json['attempts'])->sort()->values()->all());
        $this->assertContains('banned:place', $rejected[0]->payload_json['problems']);
        $this->assertSame('fallback', $this->audits($lead, 'pipeline.drafted')[0]->payload_json['hook']);
    }

    public function test_a_node_refusal_for_one_lead_does_not_stop_the_run(): void
    {
        $first = $this->withFacts($this->lead(['icp_score' => 90]));
        $second = $this->withFacts($this->lead(['icp_score' => 10]));
        $calls = 0;
        Http::fake(function () use (&$calls) {
            return ++$calls === 1 ? Http::response(self::REFUSED, 422) : $this->goodHook();
        });

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['retry']);
        $this->assertSame(1, $counts['drafted']);
        $this->assertSame(1, $first->fresh()->pipeline_attempts);
        $this->assertStringContainsString('node_rejected', $first->fresh()->pipeline_error);
        $rejected = $this->audits($first, 'pipeline.hook_rejected');
        $this->assertCount(1, $rejected);
        $this->assertSame(1, $rejected[0]->payload_json['attempts']);
        $this->assertStringStartsWith('node_rejected: HTTP 422', $rejected[0]->payload_json['problems'][0]);
        $this->assertCount(1, $this->audits($second, 'pipeline.drafted'));
        $this->assertCount(1, $this->seriesOf($second));
    }

    public function test_five_refusals_in_a_row_stop_the_run(): void
    {
        $leads = $this->leads(6);
        Http::fake(['node.test/*' => Http::response(self::REFUSED, 422)]);

        try {
            app(DraftStep::class)->run(20, Carbon::now());
            $this->fail('Five refusals in a row must stop the run.');
        } catch (AiNodeUnavailable $e) {
            $this->assertSame('the AI-node rejected 5 requests in a row — check the node/contract', $e->getMessage());
        }

        Http::assertSentCount(5);
        // Four leads got their retry; the fifth refusal stops the run before its lead is touched.
        $this->assertSame([0, 0, 1, 1, 1, 1], $leads->map(fn (Company $l): int => $l->fresh()->pipeline_attempts)->sort()->values()->all());
        $this->assertFalse(app(PipelineHealth::class)->get()['ok']);
    }

    public function test_a_node_answer_resets_the_refusal_count(): void
    {
        $this->leads(9);
        Http::fakeSequence('node.test/*')
            ->push(self::REFUSED, 422)->push(self::REFUSED, 422)->push(self::REFUSED, 422)->push(self::REFUSED, 422)
            ->push(['ok' => true, 'sentence' => self::HOOK, 'problems' => []])
            ->push(self::REFUSED, 422)->push(self::REFUSED, 422)->push(self::REFUSED, 422)->push(self::REFUSED, 422);

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(8, $counts['retry']);
        $this->assertSame(1, $counts['drafted']);
    }

    public function test_no_site_goes_straight_to_the_fallback_without_calling_the_node(): void
    {
        $this->withFacts($this->lead(), 'no_site');
        Http::fake();

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['fallback']);
        Http::assertNothingSent();
    }

    public function test_unapproved_languages_wait_and_unclear_sanctions_are_not_picked(): void
    {
        $ru = $this->isolatedCountry();
        $ru->forceFill(['default_language' => 'ru'])->save();
        $this->withFacts($this->lead(['country_code' => $ru->code]));
        $this->withFacts($this->lead(['sanctions_status' => 'unchecked']));
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(0, array_sum($counts));
        $this->assertSame(1, app(PipelineQueries::class)->waitingTemplate()->count());
        Http::assertNothingSent();
    }

    public function test_leads_of_an_unapproved_language_never_hold_back_approved_ones(): void
    {
        // 21 Russian leads rank above one English lead; only English is approved. Selecting first and checking
        // the language afterwards would take the same 20 Russian leads every run and never draft anything.
        $ru = $this->isolatedCountry();
        $ru->forceFill(['default_language' => 'ru'])->save();
        collect(range(1, 21))->each(fn () => $this->withFacts($this->lead(['country_code' => $ru->code, 'icp_score' => 90]), 'no_site'));
        $en = $this->withFacts($this->lead(['icp_score' => 10]), 'no_site');
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['fallback']);
        $this->assertSame(0, $counts['unapproved']);
        $this->assertCount(1, $this->seriesOf($en));
        $summary = app(PipelineStatus::class)->summary(Carbon::now());
        $this->assertSame(21, $summary['queue']['waiting_template']);
        $this->assertSame(['ru' => 21], (array) $summary['templates']['waiting']);
        $this->assertSame(0, $summary['queue']['to_draft']);
    }

    public function test_an_approval_withdrawn_during_the_run_is_still_caught_per_lead(): void
    {
        $first = $this->withFacts($this->lead(['icp_score' => 90]));
        $second = $this->withFacts($this->lead(['icp_score' => 10]));
        Http::fake(function () {
            config(['outreach.pipeline.approved_templates' => []]); // the owner withdraws English meanwhile

            return $this->goodHook();
        });

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        // The lead in flight fails the locked re-check, the next one the per-lead check: nothing is written.
        $this->assertSame(1, $counts['skipped']);
        $this->assertSame(1, $counts['unapproved']);
        $this->assertCount(0, $this->seriesOf($first));
        $this->assertCount(0, $this->seriesOf($second));
    }

    public function test_a_country_language_without_a_template_falls_back_to_english(): void
    {
        $fr = $this->isolatedCountry();
        $fr->forceFill(['default_language' => 'fr'])->save();
        $lead = $this->withFacts($this->lead(['country_code' => $fr->code]), 'no_site');
        Http::fake();

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['fallback']);

        $languages = Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->pluck('language')->unique()->values()->all();
        $this->assertSame(['en'], $languages);
    }

    public function test_a_tier_c_lead_is_drafted_with_the_default_tiers(): void
    {
        // Owner decision 2026-09-30: the pipeline also writes to tier C (all verified tier C leads were waiting).
        $this->assertSame(['A', 'B', 'C'], config('outreach.letter_tiers'));
        $lead = $this->withFacts($this->lead(['tier' => 'C']), 'no_site');
        Http::fake();

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['fallback']);
        $this->assertNotCount(0, $this->seriesOf($lead));
    }

    public function test_ineligible_leads_are_not_selected(): void
    {
        config(['outreach.letter_tiers' => ['A', 'B']]); // a narrowed tier setting is respected
        $excluded = $this->isolatedCountry();
        $excluded->forceFill(['excluded' => true, 'excluded_reason' => 'Test exclusion'])->save();
        $parked = $this->withFacts($this->lead());
        $parked->forceFill(['pipeline_parked_at' => now()])->save();
        $leads = collect([
            $this->withFacts($this->lead(['tier' => 'C'])),
            $this->withFacts($this->lead(['country_code' => $excluded->code])),
            $parked,
        ]);
        $written = $this->withFacts($this->lead());
        $this->draft($this->contact($written, ['full_name' => 'John Roe', 'role_type' => 'bd']));
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(0, array_sum($counts));
        Http::assertNothingSent();
        $leads->each(fn (Company $l) => $this->assertCount(0, $this->seriesOf($l)));
        $this->assertCount(1, $this->seriesOf($written));
    }

    public function test_the_best_role_receives_the_letter(): void
    {
        $lead = $this->withFacts($this->bareLead(), 'no_site');
        $bd = $this->contact($lead, ['full_name' => 'Bob Dealer', 'role_type' => 'bd']);
        $this->travel(1)->seconds();
        $ceo = $this->contact($lead, ['full_name' => 'Carol Chief', 'role_type' => 'ceo']);
        Http::fake();

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['fallback']);

        $this->assertSame(3, Message::query()->where('contact_id', $ceo->id)->count());
        $this->assertSame(0, Message::query()->where('contact_id', $bd->id)->count());
    }

    public function test_a_suppressed_best_contact_is_skipped_for_the_next_one(): void
    {
        foreach (['email', 'domain'] as $by) {
            $lead = $this->withFacts($this->bareLead(), 'no_site');
            $ceo = $this->contact($lead, ['full_name' => 'Carol Chief', 'role_type' => 'ceo', 'email' => 'carol@'.$by.'-'.uniqid().'.test']);
            $bd = $this->contact($lead, ['full_name' => 'Bob Dealer', 'role_type' => 'bd']);
            Suppression::query()->create($by === 'email'
                ? ['email' => $ceo->email, 'reason' => 'unsubscribed']
                : ['domain' => substr((string) strrchr($ceo->email, '@'), 1), 'reason' => 'hard_bounce']);
            Http::fake();

            $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['fallback'], $by);

            $this->assertSame(0, Message::query()->where('contact_id', $ceo->id)->count(), $by);
            $this->assertSame(3, Message::query()->where('contact_id', $bd->id)->count(), $by);
            $this->assertNull($lead->fresh()->pipeline_parked_at, $by);
        }
    }

    public function test_a_series_written_by_someone_else_during_the_hook_call_is_not_doubled(): void
    {
        $lead = $this->withFacts($this->lead());
        $other = $this->contact($lead, ['full_name' => 'John Roe', 'role_type' => 'bd']);
        Http::fake(function (Request $request) use ($other) {
            if (str_ends_with($request->url(), '/outreach/hook')) {
                // Claude drafts for the lead's other contact while the node is thinking.
                app(SeriesService::class)->create(Actor::system(), ['contact_id' => $other->id, 'language' => 'en', 'steps' => [
                    ['subject' => 'Hello from Khorezm', 'body' => 'Dear John, a short letter written by Claude for the test.'],
                ]], 'claude');

                return $this->goodHook();
            }

            return Http::response('', 404);
        });

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertCount(1, $this->seriesOf($lead));
        $this->assertSame(0, $counts['drafted'] + $counts['fallback'] + $counts['parked']);
        $this->assertSame(1, $counts['skipped']);
        $this->assertSame(['claude'], Message::query()->where('contact_id', $other->id)->pluck('drafted_by')->unique()->values()->all());
        $this->assertNull($lead->fresh()->pipeline_parked_at);
        $this->assertSame(0, $lead->fresh()->pipeline_attempts);
    }

    public function test_a_lead_whose_contact_disappeared_is_skipped(): void
    {
        $first = $this->withFacts($this->lead(['icp_score' => 90]));
        $second = $this->withFacts($this->lead(['icp_score' => 10]), 'no_site');
        Http::fake(function () use ($second) {
            // While the first lead's sentence is written, the second lead's only contact opts out.
            Contact::query()->where('company_id', $second->id)->update(['do_not_contact' => true]);

            return $this->goodHook();
        });

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(0, $counts['retry']);
        $this->assertSame(1, $counts['drafted']);
        $this->assertSame(1, $counts['skipped']);
        $this->assertCount(1, $this->seriesOf($first));
        $this->assertSame(0, $second->fresh()->pipeline_attempts);
        $this->assertNull($second->fresh()->pipeline_parked_at);
    }

    public function test_an_empty_company_name_parks_at_once(): void
    {
        $lead = $this->withFacts($this->lead(['name' => '{}']));
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['parked']);
        Http::assertNothingSent();
        $this->assertNotNull($lead->fresh()->pipeline_parked_at);
        $this->assertSame('company_empty', $lead->fresh()->pipeline_error);
        $parked = $this->audits($lead, 'pipeline.parked');
        $this->assertCount(1, $parked);
        $this->assertSame('company_empty', $parked[0]->payload_json['reason']);
    }

    public function test_series_refusals_park_the_lead_for_a_person(): void
    {
        $lead = $this->withFacts($this->lead(), 'no_site');
        Suppression::query()->create(['email' => strtolower((string) $lead->contacts()->value('email')), 'reason' => 'unsubscribed']);

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['parked']);
        $this->assertNotNull($lead->fresh()->pipeline_parked_at);
        $this->assertStringStartsWith('series:', $lead->fresh()->pipeline_error);
        $parked = $this->audits($lead, 'pipeline.parked');
        $this->assertCount(1, $parked);
        $this->assertStringStartsWith('series:', $parked[0]->payload_json['reason']);
    }

    public function test_the_shadow_limit_defaults_to_30_and_only_an_explicit_0_lifts_it(): void
    {
        $limit = static function (?string $env): int {
            $had = array_key_exists('OUTREACH_PIPELINE_DRAFT_LIMIT', $_SERVER) ? $_SERVER['OUTREACH_PIPELINE_DRAFT_LIMIT'] : false;
            if ($env === null) {
                unset($_SERVER['OUTREACH_PIPELINE_DRAFT_LIMIT']);
            } else {
                $_SERVER['OUTREACH_PIPELINE_DRAFT_LIMIT'] = $env;
            }
            try {
                return (require config_path('outreach.php'))['pipeline']['draft_limit'];
            } finally {
                if ($had === false) {
                    unset($_SERVER['OUTREACH_PIPELINE_DRAFT_LIMIT']);
                } else {
                    $_SERVER['OUTREACH_PIPELINE_DRAFT_LIMIT'] = $had;
                }
            }
        };

        $this->assertSame(30, $limit(null));
        $this->assertSame(30, $limit('')); // an empty value in .env is not an explicit 0
        $this->assertSame(0, $limit('0'));
        $this->assertSame(100, $limit('100'));
    }

    public function test_the_shadow_limit_stops_drafting(): void
    {
        // The dev database may already hold local-AI series: the limit allows exactly one more.
        $existing = Message::query()->where('drafted_by', 'local_ai')->where('sequence_step', 1)->count();
        config(['outreach.pipeline.draft_limit' => $existing + 1]);
        $this->leads(3, 'no_site');
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['fallback']);
        $this->assertSame(2, $counts['limit']);
    }
}
