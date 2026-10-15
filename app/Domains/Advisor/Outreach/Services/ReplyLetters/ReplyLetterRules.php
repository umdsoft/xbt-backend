<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\ReplyLetters;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Sending\SenderIdentity;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;

/**
 * What may be answered with a reply letter, and what its text may contain (owner design 2026-10-13).
 *
 * Answerable: a person's reply (kind `reply`) classified interested / later / other or not classified yet, linked to
 * a lead and a contact that may still be written to. Never: declined, unsubscribe, bounce, auto-reply, a sanctions
 * hit, a blocked country, a closed lead, an inactive or suppressed contact.
 *
 * Text: the server's letter template adds the official signature, contact details and the opt-out line, so the body
 * carries none of them; no placeholder may be left; a link is allowed only if one of our letters to this contact
 * already used it (or the IT portal) — nothing new is promised or pointed to without a person writing it.
 */
final class ReplyLetterRules
{
    public const SUBJECT_MAX = 300;

    public const BODY_MIN = 20;

    public const BODY_MAX = 6000;

    /** Classifications whose reply gets an answer; NULL (not classified yet) is answerable too. */
    public const ANSWERABLE_CLASSES = ['interested', 'later', 'other'];

    /** Lines at the end of a body where a signature would sit. */
    private const TAIL_LINES = 6;

    private const RE_PREFIX = '/^\s*(?:(?:re|aw|sv|antw|odp|ynt|ответ)\s*(?:\[\d+\])?\s*:\s*)+/iu';

    /** A closing phrase alone on its line ("Kind regards,"): nothing may follow it, the template signs. */
    private const CLOSING = '/^(?:(?:kind|best|warm|warmest|with\s+best|with\s+kind)\s+regards|regards|sincerely(?:\s+yours)?|yours\s+sincerely|best(?:\s+wishes)?|cheers|many\s+thanks|thanks|thank\s+you|с\s+уважением|с\s+наилучшими\s+пожеланиями|saygılarımla|mit\s+freundlichen\s+grüßen|cordialement|此致敬礼|此致)\s*[,.!]?$/iu';

    private const URL = '~\bhttps?://[^\s<>"\'`]+~iu';

    private const EMAIL = '/[^\s@<>]+@[^\s@<>]+\.[a-z]{2,}/iu';

    private const PHONE = '/\+\d[\d\s().-]{7,}\d/u';

    private const PLACEHOLDER = '/[{}]|\[[^\]\n]{1,40}\]/u';

    /** "Re: <subject>" exactly once, from the given subject or else the reply's (or our letter's) subject. */
    public static function subject(?string $given, Reply $reply, ?Message $anchor): string
    {
        $base = trim((string) $given) !== '' ? (string) $given : (string) ($reply->subject ?: $anchor?->subject);
        $topic = trim((string) preg_replace(self::RE_PREFIX, '', trim($base)));

        return mb_substr($topic === '' ? 'Re:' : 'Re: '.$topic, 0, self::SUBJECT_MAX);
    }

    /**
     * Why this reply must not be answered, or null when it may be.
     *
     * @return array{0: string, 1: string}|null [check, message]
     */
    public static function refusal(Reply $reply, ?Contact $contact, ?Company $company): ?array
    {
        $company?->loadMissing('country');

        return match (true) {
            $reply->kind !== 'reply' => ['not_a_reply', 'Бу хат инсон жавоби эмас (автожавоб, қайтган хат ёки обунадан чиқиш) — унга жавоб ёзилмайди.'],
            $reply->classification !== null && ! in_array($reply->classification, self::ANSWERABLE_CLASSES, true) => ['reply_not_answerable', 'Бу жавоб «'.$reply->classification.'» деб таснифланган — унга хат ёзилмайди.'],
            $contact === null || $company === null => ['unmatched', 'Хат лидга боғланмаган — жавоб ёзиб бўлмайди.'],
            ! $contact->isActive() => ['contact_inactive', 'Контакт фаол эмас (боғланилмасин/обунадан чиққан/email нотўғри).'],
            (string) $contact->email === '' => ['no_email', 'Контактнинг email манзили йўқ.'],
            Suppression::covers((string) $contact->email) => ['suppressed', 'Бу манзил юборилмайдиганлар рўйхатида.'],
            $company->sanctions_status === 'hit' || $company->stage === Stage::BLOCKED_SANCTIONS => ['sanctions_hit', 'Компания санкция рўйхатида.'],
            Stage::isClosed($company->stage) => ['lead_closed', 'Лид ёпилган.'],
            $company->country === null || $company->country->excluded => ['country_excluded', 'Давлат истисно қилинган.'],
            BlockedCountries::blocks($company->country_code) => [BlockedCountries::REASON, BlockedCountries::refusal($company->country_code)],
            default => null,
        };
    }

    /**
     * Replies a reply letter may still be written for: answerable kind and class, not marked handled, no live answer.
     * Lead-level refusals (closed, sanctions hit, blocked country) are applied too; contact-level ones are checked
     * when drafting.
     *
     * @param  Builder<Reply>  $query
     * @return Builder<Reply>
     */
    public static function needingAnswer(Builder $query): Builder
    {
        $blocked = BlockedCountries::all();

        return $query->where('kind', 'reply')
            ->where(fn (Builder $c) => $c->whereNull('classification')->orWhereIn('classification', self::ANSWERABLE_CLASSES))
            ->whereNull('handled_at')
            ->whereNotNull('contact_id')
            ->whereIn('company_id', Company::query()->select('id')
                ->whereNotIn('stage', Stage::CLOSED)
                ->where(fn (Builder $s) => $s->whereNull('sanctions_status')->orWhere('sanctions_status', '!=', 'hit'))
                ->when($blocked !== [], fn (Builder $b) => $b->whereNotIn('country_code', $blocked)))
            ->whereNotExists(fn ($m) => $m->selectRaw('1')->from('outreach_messages')
                ->whereColumn('outreach_messages.reply_id', 'outreach_replies.id')
                ->whereNotIn('outreach_messages.status', Message::RELEASED));
    }

    /**
     * Problem codes of a reply letter's text; empty = acceptable.
     *
     * @param  array<int, string>|null  $allowedUrls  normalized (self::normalizeUrl); null = any link
     *                                               (a person's own text: the rule guards Claude's drafts)
     * @return array<int, string>
     */
    public static function textProblems(string $subject, string $body, ?array $allowedUrls): array
    {
        if (! mb_check_encoding($subject.$body, 'UTF-8')) {
            return ['not_utf8'];
        }

        $problems = [];
        if (mb_strlen(trim($subject)) < 3 || mb_strlen($subject) > self::SUBJECT_MAX) {
            $problems[] = 'subject_length';
        }
        if (mb_strlen(trim($body)) < self::BODY_MIN || mb_strlen($body) > self::BODY_MAX) {
            $problems[] = 'body_length';
        }
        if (preg_match(self::PLACEHOLDER, $subject.$body) === 1) {
            $problems[] = 'placeholder_left';
        }

        foreach ($allowedUrls === null ? [] : self::urls($body) as $url) {
            if (! in_array(self::normalizeUrl($url), $allowedUrls, true)) {
                $problems[] = 'link_not_used_before';
                break;
            }
        }

        return array_values(array_unique([...$problems, ...self::signatureProblems($body)]));
    }

    /**
     * Links Claude's draft may carry: those our letters to this contact already used, the IT portal, and
     * links the other side sent in their replies (e.g. their own meeting link).
     *
     * @return array<int, string> normalized
     */
    public static function allowedUrls(Contact $contact): array
    {
        $bodies = Message::query()->where('contact_id', $contact->id)->whereNotNull('sent_at')->pluck('body')
            ->merge(Reply::query()->where('contact_id', $contact->id)->where('kind', 'reply')->pluck('body_text'));
        $urls = [LetterTemplates::PORTAL_URL];
        foreach ($bodies as $body) {
            $urls = [...$urls, ...self::urls((string) $body)];
        }

        return array_values(array_unique(array_map(self::normalizeUrl(...), $urls)));
    }

    public static function normalizeUrl(string $url): string
    {
        $url = rtrim($url, '.,;:!?)]}\'"»”’');
        if (preg_match('~^(https?)://([^/?#]+)(.*)$~i', $url, $m) !== 1) {
            return $url;
        }

        return strtolower($m[1]).'://'.strtolower($m[2]).rtrim($m[3], '/');
    }

    /** @return array<int, string> */
    private static function urls(string $text): array
    {
        preg_match_all(self::URL, $text, $m);

        return $m[0];
    }

    /** @return array<int, string> */
    private static function signatureProblems(string $body): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $body) ?: []), fn (string $l): bool => $l !== ''));
        $tail = array_slice($lines, -self::TAIL_LINES);
        $problems = [];

        foreach ($lines as $i => $line) {
            if (preg_match('/^(?:--|—|__+)$/u', $line) === 1) {
                $problems[] = 'signature_in_body';
            }
            if (preg_match(self::CLOSING, $line) === 1 && $i < count($lines) - 1) {
                $problems[] = 'text_after_closing';
            }
        }

        $id = SenderIdentity::current();
        $name = mb_strtolower(trim($id['name']));
        $exact = array_filter(array_map(fn (string $v): string => mb_strtolower(trim($v)), [$id['title'], $id['organization'], $id['office']]));
        foreach ($tail as $line) {
            $low = mb_strtolower($line);
            if (($name !== '' && str_contains($low, $name)) || in_array(rtrim($low, ','), $exact, true)) {
                $problems[] = 'signature_in_body';
            }
            if (preg_match(self::EMAIL, $line) === 1 || preg_match(self::PHONE, $line) === 1) {
                $problems[] = 'contact_details_in_signature_area';
            }
        }

        return $problems;
    }
}
