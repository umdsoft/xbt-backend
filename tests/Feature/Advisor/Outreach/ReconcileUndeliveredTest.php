<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Sending\UndeliverableLetters;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Outreach\Support\TakenBack;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/**
 * outreach:reconcile-undelivered (2026-10-09): the mail server could not reach the internet between the last real
 * delivery and the network fix, yet the CRM marked every letter it handed over as sent. The command makes the CRM
 * tell the truth: undelivered letters are cancelled (sent_at kept), a lead no letter reached goes back to verified for
 * a fresh series, a delivered first letter gets ONE follow-up draft at its real cadence, and no approved text without
 * the portal link is left to go out. Everything it writes is a draft or a cancellation, audited.
 */
class ReconcileUndeliveredTest extends OutreachTestCase
{
    private const FROM = '2026-09-30T03:04:30+05:00';

    private const TO = '2026-10-09T13:15:00+05:00';

    private const NOW = '2026-10-09T14:00:00+05:00';

    private const OLD_BODY = "Dear Jane Doe,\n\nAn old letter without the link.\n\nBest regards,";

    private User $owner;

    /** @var array{delivered: list<string>, bounced: list<string>} */
    private array $file = ['delivered' => [], 'bounced' => []];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW));
        // Letters already in the dev database never take part (parked, rolled back with the test).
        Message::query()->where('status', Message::APPROVED)->update(['status' => Message::DRAFT]);
        Message::query()->where('status', Message::SENT)->whereBetween('sent_at', [Carbon::parse(self::FROM)->subDay(), Carbon::parse(self::TO)->addDay()])->update(['status' => Message::REPLIED]);
        $this->owner = $this->viloyat();
        $this->country('XA');
        config(['outreach.blocked_countries' => ['XB']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────────────

    /** A lead letters may go to (attrs override), in `sent`, with one contact. */
    private function lead(array $attrs = [], array $contact = []): Contact
    {
        $company = $this->company($this->owner, $attrs + ['stage' => Stage::SENT, 'tier' => 'A', 'sanctions_status' => 'clear', 'country_code' => 'XA', 'industry' => 'software']);

        return $this->contact($company, $contact);
    }

    /**
     * A 3-step series. Each step: ['status' => ..., 'sent_at' => ..., 'file' => delivered|bounced, 'body' => ...].
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<int, Message> step => letter
     */
    private function series(Contact $contact, array $steps): array
    {
        $seriesId = (string) Str::uuid();
        $out = [];
        foreach ($steps as $step => $spec) {
            $status = $spec['status'] ?? Message::DRAFT;
            $letter = $this->draft($contact, [
                'series_id' => $seriesId, 'sequence_step' => $step, 'language' => 'en',
                'subject' => $step === 1 ? 'A software centre in Khorezm' : 'Re: A software centre in Khorezm',
                'body' => $spec['body'] ?? self::OLD_BODY,
            ]);
            $header = Str::uuid().'@digital-xorazm.uz';
            $letter->forceFill(array_filter([
                'status' => $status,
                'sent_at' => isset($spec['sent_at']) ? Carbon::parse($spec['sent_at']) : null,
                'scheduled_for' => isset($spec['scheduled_for']) ? Carbon::parse($spec['scheduled_for']) : null,
                'message_id_header' => isset($spec['sent_at']) ? $header : null,
                'approved_by_user_id' => $status === Message::APPROVED ? $this->owner->id : null,
                'approved_at' => $status === Message::APPROVED ? now()->subDay() : null,
            ], static fn ($v): bool => $v !== null))->save();
            if (isset($spec['file'])) {
                $this->file[$spec['file']][] = $header;
            }
            $out[$step] = $letter->fresh();
        }

        return $out;
    }

    private function sent(string $at, ?string $file = null): array
    {
        return array_filter(['status' => Message::SENT, 'sent_at' => $at, 'file' => $file]);
    }

    /** Runs the command; returns its output. */
    private function reconcile(bool $dryRun = false, array $extra = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'delivered');
        file_put_contents($path, "# delivered (Message-ID without <>)\n".implode("\n", $this->file['delivered'])
            ."\n# bounced\n".implode("\n", array_map(static fn (string $id): string => '<'.$id.'>', $this->file['bounced']))."\n");

        $code = Artisan::call('outreach:reconcile-undelivered', $extra + array_filter([
            '--from' => self::FROM,
            '--to' => self::TO,
            '--delivered-file' => $path,
            '--dry-run' => $dryRun,
        ]));
        $output = Artisan::output();
        unlink($path);
        $this->assertSame(0, $code, $output);

        return $output;
    }

    /** @return list<Message> the contact's letters created by the command (new drafts) */
    private function newDrafts(Contact $contact, array $before): array
    {
        return Message::query()->where('contact_id', $contact->id)->whereNotIn('id', array_map(fn (Message $m) => $m->id, $before))->get()->all();
    }

    private function assertCancelled(Message $letter, string $reason): void
    {
        $fresh = $letter->fresh();
        $this->assertSame(Message::CANCELLED, $fresh->status, "letter {$letter->sequence_step}");
        $this->assertSame($reason, $fresh->last_error, "letter {$letter->sequence_step}");
        $this->assertSame($letter->body, $fresh->body, 'the text stays');
        $this->assertEquals($letter->sent_at, $fresh->sent_at, 'sent_at stays');
    }

    private function assertUntouched(Message $letter): void
    {
        $fresh = $letter->fresh();
        $this->assertSame([$letter->status, $letter->last_error], [$fresh->status, $fresh->last_error], "letter {$letter->sequence_step} untouched");
    }

    // ── the undelivered set ─────────────────────────────────────────────────────

    public function test_the_undelivered_set_is_the_window_minus_the_letters_released_by_hand(): void
    {
        $from = Carbon::parse(self::FROM);
        $to = Carbon::parse(self::TO);
        $before = $this->series($this->lead(), [1 => $this->sent($from->copy()->subSecond()->toIso8601String())])[1];
        $atFrom = $this->series($this->lead(), [1 => $this->sent($from->toIso8601String())])[1];
        $beforeTo = $this->series($this->lead(), [1 => $this->sent($to->copy()->subSecond()->toIso8601String())])[1];
        $atTo = $this->series($this->lead(), [1 => $this->sent($to->toIso8601String())])[1];
        $delivered = $this->series($this->lead(), [1 => $this->sent('2026-10-03T10:00:00+05:00', 'delivered')])[1];
        $bounced = $this->series($this->lead(), [1 => $this->sent('2026-10-03T10:00:00+05:00', 'bounced')])[1];
        $failed = $this->series($this->lead(), [1 => ['status' => Message::FAILED, 'sent_at' => '2026-10-03T10:00:00+05:00']])[1];

        $this->reconcile();

        $this->assertCancelled($atFrom, TakenBack::UNDELIVERED);
        $this->assertCancelled($beforeTo, TakenBack::UNDELIVERED);
        foreach ([$before, $atTo, $delivered, $bounced, $failed] as $letter) {
            $this->assertUntouched($letter);
        }
    }

    public function test_an_undelivered_letter_keeps_its_text_and_sent_at_and_is_audited(): void
    {
        $letter = $this->series($this->lead(), [1 => $this->sent('2026-10-02T11:00:00+05:00')])[1];

        $this->reconcile();

        $this->assertCancelled($letter, TakenBack::UNDELIVERED);
        $audit = AuditEntry::query()->where('action', 'message.undelivered')->where('entity_id', $letter->id)->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame(TakenBack::UNDELIVERED, $audit->payload_json['reason']);
        $this->assertSame(1, $audit->payload_json['step']);
        $this->assertNotContains(TakenBack::UNDELIVERED, (new \ReflectionClassConstant(UndeliverableLetters::class, 'CANCEL_REASONS'))->getValue(), 'not «set aside»');
    }

    // ── a delivered first letter ────────────────────────────────────────────────

    public function test_a_delivered_first_letter_gets_one_follow_up_draft_with_the_link_due_at_once_when_its_day_passed(): void
    {
        $contact = $this->lead();
        $letters = $this->series($contact, [
            1 => $this->sent('2026-09-28T10:00:00+05:00'),                     // went out before the outage
            2 => $this->sent('2026-10-02T10:00:00+05:00'),                     // never left the mail server
            3 => ['status' => Message::DRAFT, 'scheduled_for' => '2026-10-08T10:00:00+05:00'],
        ]);

        $this->reconcile();

        $this->assertUntouched($letters[1]);
        $this->assertCancelled($letters[2], TakenBack::UNDELIVERED);
        $this->assertCancelled($letters[3], TakenBack::SUPERSEDED);
        $drafts = $this->newDrafts($contact, $letters);
        $this->assertCount(1, $drafts, 'ONE new follow-up');
        [$draft] = $drafts;
        $this->assertSame([$letters[1]->series_id, 2, Message::DRAFT], [$draft->series_id, $draft->sequence_step, $draft->status]);
        $this->assertNull($draft->approved_at, 'a person approves it');
        $this->assertNull($draft->scheduled_for, '28 Sep + 4 days has passed: due once approved');
        $this->assertStringContainsString(LetterTemplates::PORTAL_URL, $draft->body);
        $this->assertSame('Re: A software centre in Khorezm', $draft->subject);
        $this->assertSame(Stage::SENT, $contact->company->fresh()->stage);
    }

    public function test_a_first_letter_released_after_the_fix_gets_its_follow_up_four_days_after_the_fix(): void
    {
        $contact = $this->lead();
        $letters = $this->series($contact, [
            1 => $this->sent('2026-10-03T10:00:00+05:00', 'delivered'),       // held, released by hand after the fix
            2 => ['status' => Message::DRAFT, 'scheduled_for' => '2026-10-07T10:00:00+05:00'], // planned from the CRM date
            3 => ['status' => Message::DRAFT, 'scheduled_for' => '2026-10-13T10:00:00+05:00'],
        ]);

        $this->reconcile();

        $this->assertUntouched($letters[1]);
        $this->assertCancelled($letters[2], TakenBack::SUPERSEDED);
        $this->assertCancelled($letters[3], TakenBack::SUPERSEDED);
        [$draft] = $this->newDrafts($contact, $letters);
        $this->assertSame(2, $draft->sequence_step);
        $this->assertTrue(Carbon::parse(self::TO)->addDays(4)->equalTo($draft->scheduled_for), (string) $draft->scheduled_for);
        $this->assertStringContainsString(LetterTemplates::PORTAL_URL, $draft->body);
    }

    public function test_the_next_follow_up_after_a_delivered_second_letter_is_the_last_note(): void
    {
        $contact = $this->lead();
        $letters = $this->series($contact, [
            1 => $this->sent('2026-09-20T10:00:00+05:00'),
            2 => $this->sent('2026-09-24T10:00:00+05:00'),
            3 => $this->sent('2026-10-01T10:00:00+05:00'),
        ]);

        $this->reconcile();

        $this->assertCancelled($letters[3], TakenBack::UNDELIVERED);
        [$draft] = $this->newDrafts($contact, $letters);
        $this->assertSame(3, $draft->sequence_step);
        $this->assertNull($draft->scheduled_for);
        $this->assertStringContainsString(LetterTemplates::texts('en')['last_note_portal'], $draft->body);
    }

    // ── a lost first letter ─────────────────────────────────────────────────────

    public function test_a_lead_no_letter_reached_goes_back_to_verified_and_nothing_is_drafted(): void
    {
        $contact = $this->lead();
        $letters = $this->series($contact, [
            1 => $this->sent('2026-10-01T10:00:00+05:00'),
            2 => ['status' => Message::APPROVED, 'scheduled_for' => '2026-10-05T10:00:00+05:00'],
            3 => ['status' => Message::DRAFT],
        ]);

        $this->reconcile();

        $this->assertCancelled($letters[1], TakenBack::UNDELIVERED);
        $this->assertCancelled($letters[2], TakenBack::NO_PORTAL_LINK);
        $this->assertCancelled($letters[3], TakenBack::SUPERSEDED);
        $this->assertSame([], $this->newDrafts($contact, $letters), 'the pipeline drafts a fresh series, not this command');
        $company = $contact->company->fresh();
        $this->assertSame(Stage::VERIFIED, $company->stage);
        $this->assertSame('undelivered_reset', AuditEntry::query()->where('action', 'company.stage_changed')->where('entity_id', $company->id)->sole()->payload_json['reason']);
    }

    public function test_a_lead_another_letter_reached_keeps_its_stage(): void
    {
        $lost = $this->lead();
        $company = $lost->company;
        $reached = $this->contact($company, ['full_name' => 'John Roe']);
        $lostLetters = $this->series($lost, [1 => $this->sent('2026-10-01T10:00:00+05:00')]);
        $this->series($reached, [1 => $this->sent('2026-09-25T10:00:00+05:00')]);

        $this->reconcile();

        $this->assertCancelled($lostLetters[1], TakenBack::UNDELIVERED);
        $this->assertSame(Stage::SENT, $company->fresh()->stage);
    }

    public function test_a_lead_whose_contacts_all_lost_their_letters_goes_back_once(): void
    {
        $first = $this->lead();
        $second = $this->contact($first->company, ['full_name' => 'John Roe']);
        $this->series($first, [1 => $this->sent('2026-10-01T10:00:00+05:00')]);
        $this->series($second, [1 => $this->sent('2026-10-02T10:00:00+05:00')]);

        $this->reconcile();

        $this->assertSame(Stage::VERIFIED, $first->company->fresh()->stage);
        $this->assertSame(1, AuditEntry::query()->where('action', 'company.stage_changed')->where('entity_id', $first->company_id)->count());
    }

    public function test_a_reset_lead_with_older_letters_on_record_is_marked_for_a_person(): void
    {
        $lost = $this->lead();
        $bounced = $this->contact($lost->company, ['full_name' => 'John Roe', 'email_status' => 'invalid']);
        $this->series($lost, [1 => $this->sent('2026-10-01T10:00:00+05:00')]);
        $this->series($bounced, [1 => ['status' => Message::BOUNCED, 'sent_at' => '2026-09-20T10:00:00+05:00']]);

        $output = $this->reconcile();

        // No letter reached the lead, so it goes back; the pipeline drafts only leads never written to, so a person does.
        $this->assertSame(Stage::VERIFIED, $lost->company->fresh()->stage);
        $this->assertStringContainsString('reset_verified_person_drafts', $output);
    }

    // ── cancel only ─────────────────────────────────────────────────────────────

    public function test_india_is_only_cancelled_never_redrafted_or_reset(): void
    {
        $this->country('IN');
        $lost = $this->lead(['country_code' => 'IN']);
        $lostLetters = $this->series($lost, [1 => $this->sent('2026-10-01T10:00:00+05:00'), 2 => ['status' => Message::DRAFT]]);
        $followed = $this->lead(['country_code' => 'IN']);
        $followedLetters = $this->series($followed, [1 => $this->sent('2026-09-25T10:00:00+05:00'), 2 => $this->sent('2026-10-01T10:00:00+05:00')]);
        $waiting = $this->lead(['country_code' => 'IN', 'stage' => Stage::AWAITING_APPROVAL]);
        $approved = $this->series($waiting, [1 => ['status' => Message::APPROVED]]);

        $this->reconcile();

        $this->assertCancelled($lostLetters[1], TakenBack::UNDELIVERED);
        $this->assertCancelled($lostLetters[2], TakenBack::SUPERSEDED);
        $this->assertSame(Stage::SENT, $lost->company->fresh()->stage);
        $this->assertCancelled($followedLetters[2], TakenBack::UNDELIVERED);
        $this->assertSame([], $this->newDrafts($followed, $followedLetters));
        $this->assertUntouched($approved[1]);   // only India's undelivered letters are cancelled
        $this->assertSame(Stage::AWAITING_APPROVAL, $waiting->company->fresh()->stage);
    }

    public function test_leads_letters_may_not_go_to_are_only_cancelled(): void
    {
        $this->country('XB');
        $leads = [
            'sanctions unchecked' => $this->lead(['sanctions_status' => 'unchecked']),
            'blocked country' => $this->lead(['country_code' => 'XB']),
            'closed' => $this->lead(['stage' => Stage::CLOSED_DECLINED]),
        ];
        $lost = [];
        $followed = [];
        foreach ($leads as $name => $contact) {
            $lost[$name] = $this->series($contact, [1 => $this->sent('2026-10-01T10:00:00+05:00')]);
            $other = $this->contact($contact->company, ['full_name' => 'John Roe']);
            $followed[$name] = [$other, $this->series($other, [1 => $this->sent('2026-09-25T10:00:00+05:00'), 2 => $this->sent('2026-10-01T10:00:00+05:00')])];
        }
        $stages = array_map(fn (Contact $c): string => $c->company->fresh()->stage, $leads);

        $this->reconcile();

        foreach ($leads as $name => $contact) {
            $this->assertCancelled($lost[$name][1], TakenBack::UNDELIVERED);
            [$other, $letters] = $followed[$name];
            $this->assertCancelled($letters[2], TakenBack::UNDELIVERED);
            $this->assertSame([], $this->newDrafts($other, $letters), "{$name}: no draft");
            $this->assertSame($stages[$name], $contact->company->fresh()->stage, "{$name}: stage kept");
        }
    }

    public function test_a_contact_who_replied_gets_no_new_draft(): void
    {
        $contact = $this->lead();
        $letters = $this->series($contact, [1 => $this->sent('2026-09-25T10:00:00+05:00'), 2 => $this->sent('2026-10-01T10:00:00+05:00')]);
        Reply::query()->create(['message_id' => $letters[1]->id, 'company_id' => $contact->company_id, 'contact_id' => $contact->id,
            'kind' => 'reply', 'from_email' => $contact->email, 'received_at' => now()->subDays(3)]);

        $output = $this->reconcile();

        $this->assertCancelled($letters[2], TakenBack::UNDELIVERED);
        $this->assertSame([], $this->newDrafts($contact, $letters));
        $this->assertStringContainsString('no_draft:contact_replied', $output);
    }

    // ── approved letters without the portal link ────────────────────────────────

    public function test_an_approved_letter_without_the_link_is_never_left_to_go_out(): void
    {
        $waiting = $this->lead(['stage' => Stage::AWAITING_APPROVAL]);
        $first = $this->series($waiting, [1 => ['status' => Message::APPROVED], 2 => ['status' => Message::DRAFT]]);
        $followed = $this->lead();
        $follow = $this->series($followed, [1 => $this->sent('2026-09-28T10:00:00+05:00'), 2 => ['status' => Message::APPROVED, 'scheduled_for' => '2026-10-02T10:00:00+05:00']]);
        $linked = $this->lead(['stage' => Stage::AWAITING_APPROVAL]);
        $ok = $this->series($linked, [1 => ['status' => Message::APPROVED, 'body' => "Dear Jane Doe,\n\nMore: ".LetterTemplates::PORTAL_URL."\n\nBest regards,"]]);

        $this->reconcile();

        $this->assertCancelled($first[1], TakenBack::NO_PORTAL_LINK);
        $this->assertCancelled($first[2], TakenBack::SUPERSEDED);
        $this->assertSame(Stage::VERIFIED, $waiting->company->fresh()->stage, 'no letter reached it: drafted afresh');
        $this->assertCancelled($follow[2], TakenBack::NO_PORTAL_LINK);
        [$draft] = $this->newDrafts($followed, $follow);
        $this->assertSame([2, Message::DRAFT], [$draft->sequence_step, $draft->status]);
        $this->assertStringContainsString(LetterTemplates::PORTAL_URL, $draft->body);
        $this->assertUntouched($ok[1]);
        $this->assertSame(Stage::AWAITING_APPROVAL, $linked->company->fresh()->stage);
    }

    // ── dry run, idempotency, audit ─────────────────────────────────────────────

    public function test_a_dry_run_changes_nothing_and_prints_what_a_real_run_does(): void
    {
        [$letters, $contacts] = $this->mixedWindow();
        $audit = AuditEntry::query()->count();
        $messages = Message::query()->count();
        $stages = array_map(fn (Contact $c): string => $c->company->fresh()->stage, $contacts);

        $dry = $this->reconcile(dryRun: true);

        foreach ($letters as $letter) {
            $this->assertUntouched($letter);
        }
        $this->assertSame($audit, AuditEntry::query()->count());
        $this->assertSame($messages, Message::query()->count());
        $this->assertSame($stages, array_map(fn (Contact $c): string => $c->company->fresh()->stage, $contacts));
        $this->assertStringContainsString('Dry run', $dry);

        $real = $this->reconcile();

        $this->assertSame($this->countLines($dry), $this->countLines($real), 'the same counts');
        foreach (['undelivered', 'superseded', 'follow_up_draft', 'reset_verified'] as $action) {
            $this->assertStringContainsString($action, $real);
        }
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->mixedWindow();
        $this->reconcile();
        $audit = AuditEntry::query()->count();
        $snapshot = Message::query()->orderBy('id')->get(['id', 'status', 'last_error', 'scheduled_for'])->toArray();
        $stages = Company::query()->orderBy('id')->pluck('stage', 'id')->all();

        $output = $this->reconcile();

        $this->assertSame($audit, AuditEntry::query()->count(), 'no audit entry either');
        $this->assertSame($snapshot, Message::query()->orderBy('id')->get(['id', 'status', 'last_error', 'scheduled_for'])->toArray());
        $this->assertSame($stages, Company::query()->orderBy('id')->pluck('stage', 'id')->all());
        $this->assertStringContainsString('Nothing to reconcile', $output);
    }

    public function test_every_change_is_audited_and_the_run_is_summarised(): void
    {
        $this->mixedWindow();
        $since = AuditEntry::query()->max('created_at');

        $this->reconcile();

        $cancelled = Message::query()->where('status', Message::CANCELLED)->whereIn('last_error', TakenBack::REASONS)->pluck('id')->all();
        $drafted = AuditEntry::query()->where('action', 'series.follow_up_drafted')->count();
        $this->assertGreaterThan(0, count($cancelled));
        $this->assertSame(count($cancelled), AuditEntry::query()->whereIn('action', ['message.undelivered', 'message.cancelled'])->whereIn('entity_id', $cancelled)->count(), 'one entry per cancelled letter');
        $this->assertSame(2, $drafted, 'one entry per draft');
        $this->assertSame(1, AuditEntry::query()->where('action', 'company.stage_changed')->whereRaw("payload_json->>'reason' = 'undelivered_reset'")->count());
        $summary = AuditEntry::query()->where('action', 'reconcile.undelivered')->sole();
        $this->assertSame('system', $summary->actor);
        $this->assertSame(count($cancelled), array_sum(array_intersect_key($summary->payload_json['by_action'], array_flip(['undelivered', 'superseded', 'no_portal_link']))));
        $this->assertSame(2, $summary->payload_json['by_action']['follow_up_draft']);
        $this->assertSame(self::FROM, $summary->payload_json['from']);
        $this->assertNotNull($since);
    }

    // ── options ─────────────────────────────────────────────────────────────────

    public function test_the_window_end_and_the_delivered_file_are_required(): void
    {
        $this->artisan('outreach:reconcile-undelivered', ['--delivered-file' => __FILE__])->assertFailed();
        $this->artisan('outreach:reconcile-undelivered', ['--to' => self::TO])->assertFailed();
        $this->artisan('outreach:reconcile-undelivered', ['--to' => self::TO, '--delivered-file' => sys_get_temp_dir().'/missing-'.Str::random(8)])->assertFailed();
        $this->artisan('outreach:reconcile-undelivered', ['--to' => self::FROM, '--from' => self::TO, '--delivered-file' => __FILE__])->assertFailed();
    }

    /**
     * A lost lead (reset), a delivered first letter whose follow-up was lost (one draft), a released first letter
     * with a mis-planned follow-up (one draft) and an untouched lead.
     *
     * @return array{0: list<Message>, 1: list<Contact>}
     */
    private function mixedWindow(): array
    {
        $lost = $this->lead();
        $followed = $this->lead();
        $released = $this->lead();
        $quiet = $this->lead();
        $letters = [
            ...array_values($this->series($lost, [1 => $this->sent('2026-10-01T10:00:00+05:00'), 2 => ['status' => Message::DRAFT]])),
            ...array_values($this->series($followed, [1 => $this->sent('2026-09-27T10:00:00+05:00'), 2 => $this->sent('2026-10-01T10:00:00+05:00')])),
            ...array_values($this->series($released, [1 => $this->sent('2026-10-04T10:00:00+05:00', 'delivered'), 2 => ['status' => Message::DRAFT, 'scheduled_for' => '2026-10-08T10:00:00+05:00']])),
            ...array_values($this->series($quiet, [1 => $this->sent('2026-09-20T10:00:00+05:00')])),
        ];

        return [$letters, [$lost, $followed, $released, $quiet]];
    }

    /** @return list<string> the lines of the count tables (not the run banner) */
    private function countLines(string $output): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $l): bool => str_starts_with($l, '|')));
    }
}
