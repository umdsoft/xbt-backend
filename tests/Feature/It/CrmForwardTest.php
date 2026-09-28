<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\Advisor\Outreach\Models\AuditEntry as OutreachAudit;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Country;
use App\Domains\Advisor\Outreach\Models\Touch;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\It\Jobs\ForwardLeadToCrm;
use App\Domains\It\Models\Lead;
use App\Domains\It\Services\Crm\CrmForwardResult;
use App\Domains\It\Services\Crm\LeadCrmForwarder;
use App\Domains\It\Support\IpHasher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lead -> Outreach CRM, in-process, against the real Outreach services.
 * Countries use non-ISO codes (X*) like the Outreach tests, so seeded data is
 * never touched.
 */
final class CrmForwardTest extends ItTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->updateOrCreate(['code' => 'XA'], [
            'name' => 'Test XA', 'wave' => '1', 'score' => 80, 'excluded' => false, 'default_language' => 'en',
        ]);
        Country::query()->updateOrCreate(['code' => 'XE'], [
            'name' => 'Test XE', 'wave' => '1', 'score' => 10, 'excluded' => true,
            'excluded_reason' => 'Test exclusion', 'default_language' => 'en',
        ]);

        $this->owner = $this->makeAdvisor('advisor_viloyat');
        config(['it.crm.forward_leads' => true, 'it.crm.owner_login' => $this->owner->login]);
    }

    private function makeAdvisor(string $role): User
    {
        $userId = (string) Str::uuid();
        $now = now();
        $systemId = DB::connection('auth')->table('systems')->where('code', 'advisor')->value('id');
        if ($systemId === null) {
            $systemId = (string) Str::uuid();
            DB::connection('auth')->table('systems')->insert([
                'id' => $systemId, 'code' => 'advisor', 'name' => 'Advisor', 'is_active' => true,
                'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::connection('auth')->table('users')->insert([
            'id' => $userId, 'login' => 'itcrm_'.substr($userId, 0, 8), 'password' => bcrypt('secret'),
            'name' => 'CRM owner', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::connection('auth')->table('user_system_access')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'system_id' => $systemId,
            'role' => $role, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }

    /** @param  array<string, mixed>  $attrs */
    private function lead(array $attrs = []): Lead
    {
        $tag = Str::lower(Str::random(8));

        return Lead::query()->create(array_merge([
            'company' => 'Acme '.$tag,
            'country' => 'XA',
            'sector' => 'bpo',
            'team_size' => '51-200',
            'interest' => 'open_center',
            'name' => 'Jane Doe',
            'email' => 'jane@acme-'.$tag.'.test',
            'phone' => '+49 30 123',
            'call_request' => ['date' => '2026-10-10', 'time_from' => '10:00', 'time_to' => '11:00', 'timezone' => 'Europe/Berlin'],
            'message' => 'We want a delivery centre.',
            'locale' => 'en',
            'consent_at' => now(),
            'ip_hash' => IpHasher::hash('203.0.113.1'),
            'status' => Lead::STATUS_NEW,
        ], $attrs));
    }

    public function test_flag_off_does_nothing(): void
    {
        config(['it.crm.forward_leads' => false]);
        $lead = $this->lead();
        $companies = Company::query()->count();

        ForwardLeadToCrm::dispatchSync($lead->id);

        $this->assertSame($companies, Company::query()->count());
        $this->assertNull($lead->refresh()->crm_forwarded_at);
        $this->assertSame(0, $lead->crm_attempts);
    }

    public function test_new_company_contact_and_touch_created_once(): void
    {
        $lead = $this->lead();
        $domain = substr($lead->email, strpos($lead->email, '@') + 1);

        ForwardLeadToCrm::dispatchSync($lead->id);

        $lead->refresh();
        $this->assertNotNull($lead->crm_forwarded_at);
        $this->assertNull($lead->crm_last_error);

        $company = Company::query()->findOrFail($lead->crm_company_id);
        $this->assertSame($domain, $company->domain);
        $this->assertSame($lead->company, $company->name);
        $this->assertSame('XA', $company->country_code);
        $this->assertSame(Stage::FOUND, $company->stage, 'initial stage from the stage machine');
        $this->assertSame(LeadCrmForwarder::SOURCE, $company->source);
        $this->assertSame('bpo_kpo', $company->industry);
        $this->assertSame(51, $company->employees);
        $this->assertSame($this->owner->id, $company->owner_user_id);

        $contact = Contact::query()->findOrFail($lead->crm_contact_id);
        $this->assertSame($lead->email, $contact->email);
        $this->assertSame('Jane Doe', $contact->full_name);
        $this->assertSame('unknown', $contact->email_status);
        $this->assertSame($company->id, $contact->company_id);

        $touch = Touch::query()->findOrFail($lead->crm_touch_id);
        $this->assertSame('in', $touch->direction);
        $this->assertSame('other', $touch->channel);
        $this->assertSame('system', $touch->via);
        $this->assertStringContainsString($lead->id, $touch->summary);
        $this->assertStringContainsString('Interest: open_center', $touch->summary);

        $this->assertTrue(OutreachAudit::query()->where('action', 'it.web_lead_forwarded')
            ->where('entity_id', $company->id)->exists());

        // Second run: idempotent.
        ForwardLeadToCrm::dispatchSync($lead->id);
        $result = app(LeadCrmForwarder::class)->forward($lead->id);

        $this->assertSame(CrmForwardResult::SKIPPED, $result->outcome);
        $this->assertSame(1, Company::query()->where('domain', $domain)->count());
        $this->assertSame(1, Contact::query()->where('email', $lead->email)->count());
        $this->assertSame(1, Touch::query()->where('company_id', $company->id)->count());
    }

    public function test_dedupes_with_existing_company_by_email_domain(): void
    {
        $tag = Str::lower(Str::random(8));
        $existing = Company::query()->create([
            'name' => 'Existing Acme', 'domain' => 'acme-'.$tag.'.test', 'country_code' => 'XA',
            'owner_user_id' => $this->owner->id, 'stage' => Stage::SENT, 'created_by' => $this->owner->id,
        ]);
        $lead = $this->lead(['email' => 'bob@acme-'.$tag.'.test', 'company' => 'Acme (web form spelling)']);

        ForwardLeadToCrm::dispatchSync($lead->id);

        $lead->refresh();
        $this->assertSame($existing->id, $lead->crm_company_id);
        $this->assertSame(1, Company::query()->where('domain', 'acme-'.$tag.'.test')->count());
        $this->assertSame('Existing Acme', $existing->refresh()->name, 'CRM data is not overwritten');
        $this->assertSame(Stage::REPLIED, $existing->stage, 'sent -> replied: the inbound lead answers our letter');
        $this->assertTrue(Contact::query()->where('email', 'bob@acme-'.$tag.'.test')->where('company_id', $existing->id)->exists());
        $this->assertSame(1, Touch::query()->where('company_id', $existing->id)->count());
    }

    public function test_existing_contact_email_matches_its_company(): void
    {
        $tag = Str::lower(Str::random(8));
        $existing = Company::query()->create([
            'name' => 'Other name', 'domain' => 'other-'.$tag.'.test', 'country_code' => 'XA',
            'owner_user_id' => $this->owner->id, 'stage' => Stage::FOUND, 'created_by' => $this->owner->id,
        ]);
        $contact = Contact::query()->create([
            'company_id' => $existing->id, 'full_name' => 'Known Person', 'email' => 'known.'.$tag.'@gmail.com',
            'email_status' => 'verified',
        ]);
        $lead = $this->lead(['email' => 'known.'.$tag.'@gmail.com']);

        ForwardLeadToCrm::dispatchSync($lead->id);

        $lead->refresh();
        $this->assertSame($existing->id, $lead->crm_company_id);
        $this->assertSame($contact->id, $lead->crm_contact_id);
        $this->assertSame('Known Person', $contact->refresh()->full_name);
        $this->assertSame(Stage::FOUND, $existing->refresh()->stage);
    }

    public function test_free_mail_matches_company_by_name(): void
    {
        $tag = Str::lower(Str::random(8));
        $existing = Company::query()->create([
            'name' => 'Named Co '.$tag, 'domain' => 'named-'.$tag.'.test', 'country_code' => 'XA',
            'owner_user_id' => $this->owner->id, 'stage' => Stage::FOUND, 'created_by' => $this->owner->id,
        ]);
        $lead = $this->lead(['email' => 'ceo.'.$tag.'@gmail.com', 'company' => 'named co '.strtoupper($tag)]);

        ForwardLeadToCrm::dispatchSync($lead->id);

        $this->assertSame($existing->id, $lead->refresh()->crm_company_id);
    }

    public function test_free_mail_without_match_is_rejected_and_lead_kept(): void
    {
        $lead = $this->lead(['email' => 'someone.'.Str::lower(Str::random(8)).'@gmail.com']);

        $result = app(LeadCrmForwarder::class)->forward($lead->id);

        $this->assertSame(CrmForwardResult::REJECTED, $result->outcome);
        $this->assertSame('no_company_domain', $result->reason);
        $lead->refresh();
        $this->assertNull($lead->crm_forwarded_at);
        $this->assertStringStartsWith('no_company_domain', (string) $lead->crm_last_error);
        $this->assertSame(1, $lead->crm_attempts);
        $this->assertSame(Lead::STATUS_NEW, $lead->status);
    }

    public function test_country_outside_target_list_is_rejected(): void
    {
        $unknown = $this->lead(['country' => 'XZ']);
        $excluded = $this->lead(['country' => 'XE']);

        $this->assertSame('country_unknown', app(LeadCrmForwarder::class)->forward($unknown->id)->reason);
        $this->assertSame('country_excluded', app(LeadCrmForwarder::class)->forward($excluded->id)->reason);
        $this->assertFalse(Company::query()->whereIn('domain', [
            substr($unknown->email, strpos($unknown->email, '@') + 1),
            substr($excluded->email, strpos($excluded->email, '@') + 1),
        ])->exists());
    }

    public function test_owner_must_be_an_advisor_with_outreach_manage(): void
    {
        $bolinma = $this->makeAdvisor('advisor_bolinma');
        config(['it.crm.owner_login' => $bolinma->login]);

        $result = app(LeadCrmForwarder::class)->forward($this->lead()->id);

        $this->assertSame('crm_owner_not_configured', $result->reason);

        config(['it.crm.owner_login' => null]);
        $this->assertSame('crm_owner_not_configured', app(LeadCrmForwarder::class)->forward($this->lead()->id)->reason);
    }

    public function test_duplicate_race_is_transient_other_rule_violations_are_permanent(): void
    {
        $this->assertTrue(LeadCrmForwarder::isTransient(new RuleViolation(RuleViolation::DUPLICATE, 'raced')));
        $this->assertFalse(LeadCrmForwarder::isTransient(new RuleViolation(RuleViolation::COUNTRY_UNKNOWN, 'x')));
        $this->assertFalse(LeadCrmForwarder::isTransient(new RuleViolation(RuleViolation::COUNTRY_EXCLUDED, 'x')));
    }

    public function test_second_lead_of_the_same_company_reuses_it(): void
    {
        $first = $this->lead();
        $domain = substr($first->email, strpos($first->email, '@') + 1);
        $second = $this->lead(['email' => 'cto@'.$domain, 'name' => 'John Roe', 'company' => $first->company]);

        ForwardLeadToCrm::dispatchSync($first->id);
        ForwardLeadToCrm::dispatchSync($second->id);

        $this->assertSame($first->refresh()->crm_company_id, $second->refresh()->crm_company_id);
        $this->assertSame(1, Company::query()->where('domain', $domain)->count());
        $this->assertSame(2, Contact::query()->where('company_id', $first->crm_company_id)->count());
        $this->assertSame(2, Touch::query()->where('company_id', $first->crm_company_id)->count());
    }

    public function test_touch_is_not_duplicated_when_lead_bookkeeping_was_lost(): void
    {
        $lead = $this->lead();
        ForwardLeadToCrm::dispatchSync($lead->id);
        $companyId = $lead->refresh()->crm_company_id;

        // Simulate a crash after the CRM commit but before the lead was marked.
        Lead::query()->whereKey($lead->id)->update(['crm_forwarded_at' => null]);
        ForwardLeadToCrm::dispatchSync($lead->id);

        $this->assertSame($companyId, $lead->refresh()->crm_company_id);
        $this->assertSame(1, Touch::query()->where('company_id', $companyId)->count());
        $this->assertSame(1, Company::query()->whereKey($companyId)->count());
    }
}
