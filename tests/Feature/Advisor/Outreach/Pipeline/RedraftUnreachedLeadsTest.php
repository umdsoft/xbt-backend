<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\Sending\GuardDecision;
use App\Domains\Advisor\Outreach\Services\Sending\SendGuard;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Outreach\Support\TakenBack;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/**
 * Owner intent 2026-10-16: a verified lead gets letters when nobody has actually been written to on a current,
 * working contact. Letters cancelled before they went out (any reason: the RU/BY archive, a stopped series, the
 * reconcile) reached nobody; a contact whose letter bounced is never written to again, but a new verified contact
 * of the same lead is; a delivered letter, a reply or a live (or rejected) draft keeps the lead out.
 */
class RedraftUnreachedLeadsTest extends OutreachTestCase
{
    private const HOOK = 'Acme Soft builds payment apps for banks in the Baltic states from its offices in Riga and Vilnius.';

    protected function setUp(): void
    {
        parent::setUp();
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        config([
            'outreach.pipeline.ai_node_url' => 'http://node.test',
            'outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')],
            'outreach.pipeline.draft_limit' => 0,
            'outreach.send.hold_mx' => [],
        ]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['node.test/outreach/hook' => Http::response(['ok' => true, 'sentence' => self::HOOK, 'problems' => []])]);
    }

    private function lead(): Company
    {
        $company = $this->company($this->viloyat(), [
            'name' => 'Acme Soft', 'domain' => 'acme-'.uniqid().'.test', 'tier' => 'A', 'industry' => 'software',
            'stage' => Stage::VERIFIED, 'sanctions_status' => 'clear', 'country_code' => $this->isolatedCountry()->code,
        ]);
        $company->forceFill(['facts' => [
            'what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => ['Offices in Riga and Vilnius.'],
            'source_url' => 'https://'.$company->domain.'/', 'domain' => $company->domain, 'fetched_at' => now()->toIso8601String(),
            'model' => 'qwen3.6', 'status' => 'ok',
        ]])->save();

        return $company->fresh();
    }

    /**
     * An old series of the contact: one row per [status, last_error] step.
     *
     * @param  array<int, array{0: string, 1?: ?string}>  $steps
     */
    private function oldSeries(Contact $contact, array $steps): string
    {
        $series = (string) Str::uuid();
        foreach (array_values($steps) as $i => $step) {
            $letter = $this->draft($contact, ['series_id' => $series, 'sequence_step' => $i + 1]);
            $sent = in_array($step[0], [Message::SENT, Message::REPLIED, Message::BOUNCED], true);
            $letter->forceFill([
                'status' => $step[0], 'last_error' => $step[1] ?? null,
                'sent_at' => $sent ? now()->subDays(6) : null,
                'message_id_header' => $sent ? Str::uuid().'@invest.test' : null,
            ])->save();
        }

        return $series;
    }

    private function draftable(Company $lead): bool
    {
        return app(PipelineQueries::class)->toDraft()->whereKey($lead->id)->exists();
    }

    /** @return \Illuminate\Support\Collection<int, Message> the lead's live series (drafts) */
    private function newSeries(Company $lead)
    {
        return Message::query()->whereIn('contact_id', Contact::query()->where('company_id', $lead->id)->select('id'))
            ->where('status', Message::DRAFT)->orderBy('sequence_step')->get();
    }

    public function test_a_lead_whose_letters_were_cancelled_before_going_out_is_drafted_and_its_new_series_can_go(): void
    {
        $lead = $this->lead();
        $contact = $this->contact($lead, ['role_type' => 'cto']);
        $old = $this->oldSeries($contact, [[Message::CANCELLED], [Message::CANCELLED, 'series_stopped:blocked_country:RU'], [Message::CANCELLED]]);

        $this->assertTrue($this->draftable($lead));
        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['drafted']);

        $series = $this->newSeries($lead);
        $this->assertCount(3, $series);
        $this->assertTrue($series->every(fn (Message $m): bool => $m->contact_id === $contact->id && $m->series_id !== $old));
        $this->assertSame(Stage::AWAITING_APPROVAL, $lead->fresh()->stage);

        // The old cancelled series does not trip the send guard of the new one.
        $first = $series->first();
        $first->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();
        $this->assertSame(GuardDecision::SEND, app(SendGuard::class)->check($first->fresh(['contact.company.country']))->action);
    }

    public function test_a_bounced_contact_is_left_and_the_new_verified_contact_gets_the_letters(): void
    {
        $lead = $this->lead();
        $bounced = $this->contact($lead, ['role_type' => 'ceo', 'full_name' => 'Old Boss']);   // ranks first by role
        $this->oldSeries($bounced, [[Message::BOUNCED, 'DSN 5.2.2'], [Message::CANCELLED, 'series_stopped:bounced'], [Message::CANCELLED, TakenBack::SUPERSEDED]]);
        $fresh = $this->contact($lead, ['role_type' => 'other', 'full_name' => 'New Person']);

        $this->assertTrue($this->draftable($lead));
        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['drafted']);

        $series = $this->newSeries($lead);
        $this->assertCount(3, $series);
        $this->assertTrue($series->every(fn (Message $m): bool => $m->contact_id === $fresh->id), 'never the bounced address');
    }

    public function test_a_bounced_contact_alone_is_not_drafted_again(): void
    {
        $lead = $this->lead();
        $this->oldSeries($this->contact($lead), [[Message::BOUNCED, 'DSN 5.2.2'], [Message::CANCELLED, 'series_stopped:bounced']]);
        $invalid = $this->lead();
        $this->contact($invalid, ['email_status' => 'invalid']);

        $this->assertFalse($this->draftable($lead));
        $this->assertFalse($this->draftable($invalid));
    }

    public function test_a_delivered_letter_a_reply_or_a_live_draft_keeps_the_lead_out(): void
    {
        $delivered = $this->lead();
        $this->oldSeries($this->contact($delivered), [[Message::SENT], [Message::CANCELLED, 'series_stopped:replied']]);

        $replied = $this->lead();
        $person = $this->contact($replied);
        $this->oldSeries($person, [[Message::CANCELLED, TakenBack::SUPERSEDED]]);
        Reply::query()->create([
            'company_id' => $replied->id, 'contact_id' => $person->id, 'kind' => 'reply', 'from_email' => $person->email,
            'received_at' => now(), 'body_text' => 'Thanks', 'imap_message_id' => 'r-'.Str::uuid().'@x.test',
        ]);

        $live = $this->lead();
        $this->oldSeries($this->contact($live), [[Message::DRAFT]]);
        $this->contact($live, ['role_type' => 'other']);   // even with a second, unwritten contact

        $unknownDelivery = $this->lead();
        $this->oldSeries($this->contact($unknownDelivery), [[Message::SEND_UNKNOWN]]);

        foreach (['delivered' => $delivered, 'replied' => $replied, 'live draft' => $live, 'send_unknown' => $unknownDelivery] as $case => $lead) {
            $this->assertFalse($this->draftable($lead), $case);
        }
    }

    public function test_a_lead_where_someone_replied_is_never_drafted_even_for_another_contact(): void
    {
        $lead = $this->lead();
        $this->oldSeries($this->contact($lead, ['role_type' => 'ceo']), [[Message::REPLIED]]);
        $this->contact($lead, ['role_type' => 'other']);

        $this->assertFalse($this->draftable($lead), 'a conversation started: no cold series to a colleague');
    }

    public function test_a_lead_whose_old_contact_received_a_letter_is_drafted_for_its_new_contact_only(): void
    {
        $lead = $this->lead();
        $this->oldSeries($this->contact($lead, ['role_type' => 'ceo']), [[Message::SENT]]);
        $fresh = $this->contact($lead, ['role_type' => 'other']);

        $this->assertTrue($this->draftable($lead));
        app(DraftStep::class)->run(20, Carbon::now());
        $series = $this->newSeries($lead);
        $this->assertCount(3, $series);
        $this->assertTrue($series->every(fn (Message $m): bool => $m->contact_id === $fresh->id));
    }
}
