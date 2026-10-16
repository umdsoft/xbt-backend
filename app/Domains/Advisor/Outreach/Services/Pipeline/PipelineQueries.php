<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\LetterTiers;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which leads each pipeline step works on (spec 2026-09-29 §4.1). Shared by
 * the steps and the status panel. No ordering here so count() stays valid.
 */
final class PipelineQueries
{
    /** A letter on its way, or one a person rejected and still decides on: the lead waits. */
    private const LIVE = [Message::DRAFT, Message::APPROVED, Message::SENDING, Message::REJECTED];

    /**
     * Letters that reached the contact or may have (send_unknown, a person decides), or that its address refused
     * (bounced, failed): that contact is never drafted again. A cancelled letter never went out, whatever its reason
     * (the RU/BY archive, a stopped series, the reconcile's take-back, Support\TakenBack), and does not count.
     */
    private const SPENT = [Message::SENT, Message::REPLIED, Message::SEND_UNKNOWN, Message::BOUNCED, Message::FAILED];

    /** Reasons of cancelled letters that say the contact answered (InboundProcessor::stopSeries). */
    private const ANSWERED = ['series_stopped:replied', 'series_stopped:unsubscribed'];

    /**
     * Facts to read again: no usable site (no_site/thin) found on another domain than the lead's current one, so a
     * domain corrected in the CRM is read again. Facts stored before facts.domain existed count as another domain.
     */
    private const STALE_FACTS = "coalesce(outreach_companies.facts->>'status', '') in ('no_site', 'thin')"
        ." and coalesce(outreach_companies.facts->>'domain', '') <> coalesce(outreach_companies.domain, '')";

    /** @return Builder<Company> */
    public function toVerify(): Builder
    {
        return self::notBlocked(Company::query())
            ->where('stage', Stage::FOUND)
            ->whereNull('pipeline_parked_at')
            ->whereHas('contacts', fn (Builder $c) => $c->active()->where('email_status', 'verified'));
    }

    /**
     * Leads outside the blocked countries (Support\BlockedCountries): no step works on the others, which
     * outreach:archive-blocked-countries archives (owner decision 2026-10-02).
     *
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public static function notBlocked(Builder $query): Builder
    {
        return $query->whereNotIn('outreach_companies.country_code', BlockedCountries::all());
    }

    /** @return Builder<Company> leads without facts, or whose facts are to be read again (STALE_FACTS) */
    public function toFacts(): Builder
    {
        return $this->ready()->where(fn (Builder $q) => $q->whereNull('facts')->orWhereRaw(self::STALE_FACTS));
    }

    /**
     * Draftable leads whose letter language is approved. The language is filtered here, in SQL, so leads
     * waiting for a template never fill the batch ahead of leads that can be drafted (final review I1).
     *
     * @return Builder<Company>
     */
    public function toDraft(): Builder
    {
        return $this->draftable()->whereHas('country', fn (Builder $k) => $k->whereIn(
            DB::raw(self::letterLanguageSql()), LetterTemplates::approvedLanguages(),
        ));
    }

    /**
     * Draftable leads whose letter language is not approved yet: never attempted, only counted (spec §4.2).
     *
     * @return Builder<Company>
     */
    public function waitingTemplate(): Builder
    {
        return $this->draftable()->whereHas('country', fn (Builder $k) => $k->whereNotIn(
            DB::raw(self::letterLanguageSql()), LetterTemplates::approvedLanguages(),
        ));
    }

    /** @return array<string, int> letter language => leads waiting for its approval */
    public function waitingTemplateByLanguage(): array
    {
        return $this->waitingTemplate()->toBase()
            ->join('outreach_countries as letter_country', 'letter_country.code', '=', 'outreach_companies.country_code')
            ->selectRaw(self::letterLanguageSql('letter_country.default_language').' as language, count(*) as leads')
            ->groupBy('language')->orderBy('language')
            ->pluck('leads', 'language')->map(fn ($n): int => (int) $n)->all();
    }

    /**
     * The order the facts and draft steps take leads in: first the leads no step failed on, by ICP score; then
     * the leads a step failed on, the longest-waiting first, so a lead that fails (an error, an AI-node outage,
     * an unreachable site, a rejected sentence) is never the first pick of the next run (final review I2).
     *
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function inTurn(Builder $query): Builder
    {
        return $query->orderByRaw('pipeline_tried_at asc nulls first')
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Leads for the automatic sanctions screening (SanctionsStep): ready, `unchecked`, with facts in (so a brand
     * name the site gave is screened too) and no possible match recorded against this dataset version (a possible
     * match waits for a person in «Санкция кўриги»; it is screened again once, against the next version, so the
     * person sees the current candidates).
     *
     * @return Builder<Company>
     */
    public function toScreen(string $datasetVersion): Builder
    {
        return $this->withFacts($this->ready([Stage::VERIFIED, Stage::SANCTIONS_REVIEW]))
            ->where('sanctions_status', 'unchecked')
            ->whereNotExists(fn ($audit) => $audit->from('outreach_audit_log as screened')
                ->where('screened.entity', 'company')
                ->whereRaw('screened.entity_id = outreach_companies.id::text')
                ->where('screened.action', SanctionsStep::POSSIBLE_MATCH)
                ->whereRaw("screened.payload_json->>'dataset' = ?", [$datasetVersion]));
    }

    /** @return Builder<Company> ready (in «Текширилди» or «Санкция кўриги») with facts, but not sanctions `clear` yet */
    public function waitingSanctions(): Builder
    {
        return $this->withFacts($this->ready([Stage::VERIFIED, Stage::SANCTIONS_REVIEW]))->where('sanctions_status', '!=', 'clear')
            ->where(fn (Builder $q) => $this->neverWrittenTo($q));
    }

    /**
     * Contacts a series may go to (owner intent 2026-10-16): active, a verified address, and nothing ever spent on
     * them (SPENT), no cancelled letter saying they answered, no reply or opt-out from them. DraftStep picks among
     * exactly these.
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public static function unwrittenContacts(Builder $contacts): Builder
    {
        return $contacts->active()
            ->where('email_status', 'verified')->whereNotNull('email')->where('email', '!=', '')
            ->whereDoesntHave('messages', fn (Builder $m) => $m->where(fn (Builder $q) => $q
                ->whereIn('status', self::SPENT)->orWhereIn('last_error', self::ANSWERED)))
            ->whereNotExists(fn ($r) => $r->selectRaw('1')->from('outreach_replies')
                ->whereColumn('outreach_replies.contact_id', 'outreach_contacts.id')
                ->whereIn('outreach_replies.kind', ['reply', 'unsubscribe']));
    }

    /**
     * Nobody has actually been written to on a working contact: one unwrittenContacts() is left, no letter of the
     * lead is live (LIVE), and nobody at the lead replied or opted out (a conversation is a person's, never a new
     * cold series to a colleague).
     *
     * @param  Builder<Company>  $leads
     * @return Builder<Company>
     */
    private function neverWrittenTo(Builder $leads): Builder
    {
        return $leads
            ->whereHas('contacts', fn (Builder $c) => self::unwrittenContacts($c))
            ->whereDoesntHave('contacts.messages', fn (Builder $m) => $m->whereIn('status', [...self::LIVE, Message::REPLIED]))
            ->whereNotExists(fn ($r) => $r->selectRaw('1')->from('outreach_replies')
                ->whereColumn('outreach_replies.company_id', 'outreach_companies.id')
                ->whereIn('outreach_replies.kind', ['reply', 'unsubscribe']));
    }

    /** @return Builder<Company> */
    public function parked(): Builder
    {
        return Company::query()->whereNotNull('pipeline_parked_at');
    }

    /**
     * The language a lead's letter is written in (spec §6.1): its country's language when a template exists for
     * it, otherwise English. letterLanguageSql() is the same rule for the selections; keep both together.
     */
    public function letterLanguage(Company $company): string
    {
        $lang = (string) ($company->country?->default_language ?: 'en');

        return LetterTemplates::has($lang) ? $lang : 'en';
    }

    /** letterLanguage() in SQL, over a country's default_language column. */
    private static function letterLanguageSql(string $column = 'outreach_countries.default_language'): string
    {
        $templates = implode(', ', array_map(static fn (string $l): string => "'{$l}'", LetterTemplates::LANGUAGES));

        return "(case when {$column} in ({$templates}) then {$column} else 'en' end)";
    }

    /** @return Builder<Company> ready, with facts and sanctions `clear`, a contact to write to and never written to */
    private function draftable(): Builder
    {
        return $this->withFacts($this->ready())
            ->where('sanctions_status', 'clear')
            // Cancelled letters reached nobody (incl. the reconcile's take-backs, Support\TakenBack): drafted afresh.
            ->where(fn (Builder $q) => $this->neverWrittenTo($q));
    }

    /**
     * Facts the letter can use: present and not waiting to be read again.
     *
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    private function withFacts(Builder $query): Builder
    {
        return $query->whereNotNull('facts')->whereRaw('not ('.self::STALE_FACTS.')');
    }

    /**
     * @param  list<string>  $stages  verified by default; the sanctions selections add «Санкция кўриги»
     * @return Builder<Company> leads of a letter tier in these stages, in an allowed and not blocked country, that nobody parked
     */
    private function ready(array $stages = [Stage::VERIFIED]): Builder
    {
        return self::notBlocked(Company::query())
            ->whereIn('stage', $stages)
            ->whereIn('tier', LetterTiers::all())
            ->whereNull('pipeline_parked_at')
            ->whereHas('country', fn (Builder $k) => $k->where('excluded', false));
    }
}
