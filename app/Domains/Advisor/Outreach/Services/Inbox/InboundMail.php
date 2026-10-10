<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Inbox;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Message;

/**
 * One incoming mail, parsed and sorted WITHOUT AI (PLAN-send.md §7):
 *
 *   bounce       delivery status notification (DSN); hard when status 5.x.x
 *   auto_reply   out-of-office and other machine replies (RFC 3834 headers, subjects)
 *   unsubscribe  a person asking to be removed — honoured immediately (CLAUDE.md rule 5)
 *   reply        everything else; Claude classifies it later via MCP
 *
 * The text is untrusted data. Nothing here interprets it beyond keyword checks.
 */
final class InboundMail
{
    public const BODY_LIMIT = 20000;

    private const UNSUBSCRIBE_PHRASES = [
        'unsubscribe', 'remove me', 'take me off', 'stop emailing', 'stop sending', 'do not contact',
        "don't contact", 'opt out', 'opt-out', 'not interested, please remove',
        'отписаться', 'отпишите', 'не пишите', 'удалите меня',          // ru
        'abonelikten çık', 'listeden çıkar', 'bana yazmayın',            // tr
        'abmelden', 'austragen', 'nicht mehr kontaktieren',              // de
    ];

    /**
     * Wording receivers use when they refuse our server's reputation, not the
     * address or their own policy (Gmail, Microsoft S3150/5.7.606, DNSBLs).
     */
    private const IP_BLOCK_MARKERS = [
        'not authorized to send', 'block list', 'blocklist', 'blacklist', 'spamhaus', 'reputation',
        'banned sending ip', 'banned sender', 's3150', 'dnsbl', 'rbl', 'blocked using', 'is listed',
        'listed at', 'spamcop', 'barracuda', 'sorbs', 'uceprotect', 'poor reputation', 'ip address is blocked',
    ];

    /**
     * Postfix's wording for a 5xx SMTP greeting ("host X refused to talk to me: 554 ..."),
     * and the lookup page Proofpoint names when it refuses an IP ("554 Blocked - see
     * https://ipcheck.proofpoint.com/?ip=..."). The receiver refused the connection before
     * any recipient was named: it is about our server, whatever the status code.
     */
    private const CONNECT_REFUSAL_MARKERS = ['refused to talk to me', 'ipcheck.proofpoint.com'];

    private const AUTO_SUBJECT_PREFIXES = [
        'automatic reply', 'auto reply', 'autoreply', 'auto:', 'out of office', 'out of the office',
        'abwesenheitsnotiz', 'автоответ', 'otomatik yanıt', 'réponse automatique',
    ];

    /**
     * @param  array<int, string>  $references  In-Reply-To + References ids, without angle brackets
     */
    public function __construct(
        public readonly ?string $messageId,
        public readonly array $references,
        public readonly ?string $fromEmail,
        public readonly ?string $subject,
        public readonly string $text,
        public readonly Carbon $receivedAt,
        public readonly string $kind,
        public readonly ?string $bounceRecipient = null,
        public readonly ?string $bounceStatus = null,
        public readonly ?string $bounceDiagnostic = null,
        public readonly ?string $bounceRemoteMta = null,
    ) {}

    public static function parse(string $raw): self
    {
        $m = Message::from($raw, true);

        $messageId = self::bareId($m->getHeaderValue('Message-ID'));
        // Raw values: the parsed ID headers drop the angle brackets we match on.
        $refs = self::ids((string) $m->getHeader('In-Reply-To')?->getRawValue().' '.(string) $m->getHeader('References')?->getRawValue());
        $from = $m->getHeader('From');
        $fromEmail = $from instanceof AddressHeader ? strtolower((string) $from->getEmail()) : null;
        $subject = $m->getHeaderValue('Subject');
        $text = Str::limit((string) ($m->getTextContent() ?? ''), self::BODY_LIMIT, '');
        $received = self::date($m->getHeaderValue('Date'));

        [$bounceRecipient, $bounceStatus, $originalId, $diagnostic, $remoteMta] = self::dsn($m);
        if ($bounceStatus !== null) {
            return new self($messageId, array_values(array_filter([$originalId, ...$refs])), $fromEmail, $subject, $text, $received, 'bounce', $bounceRecipient, $bounceStatus, $diagnostic, $remoteMta);
        }

        $kind = match (true) {
            self::isAutoReply($m, (string) $subject) => 'auto_reply',
            self::asksToUnsubscribe((string) $subject, $text) => 'unsubscribe',
            default => 'reply',
        };

        return new self($messageId, $refs, $fromEmail, $subject, $text, $received, $kind);
    }

    public function isHardBounce(): bool
    {
        return $this->kind === 'bounce' && str_starts_with((string) $this->bounceStatus, '5');
    }

    /**
     * The receiver refused our SERVER's reputation (IP on a block list, not
     * authorized, banned sender) — e.g. Gmail's "The IP you're using ... is not
     * authorized". A 5.7.x alone is not enough: most 5.7.x are the recipient's
     * own policy (SPF/DMARC settings, closed group mailboxes) or our own server.
     * A permanent refusal at connect time (isConnectRefusal) is one too.
     */
    public function isPolicyBlock(): bool
    {
        if ($this->kind !== 'bounce' || $this->isOwnServerRefusal()) {
            return false;
        }

        return $this->isConnectRefusal()
            || (str_starts_with((string) $this->bounceStatus, '5.7.') && Str::contains(strtolower($this->diagnosticText()), self::IP_BLOCK_MARKERS));
    }

    /**
     * The receiver refused our server in its SMTP greeting, before any address
     * was named (Proofpoint's "554 Blocked"; Postfix with smtp_skip_5xx_greeting = no
     * bounces it as Status 5.0.0). Never a dead address. Only permanent (5.x.x):
     * a 4.x.x notice may be a delay warning while Postfix still retries.
     */
    public function isConnectRefusal(): bool
    {
        if ($this->kind !== 'bounce' || ! str_starts_with((string) $this->bounceStatus, '5')) {
            return false;
        }
        // The human part is folded by Postfix: "refused to" / "    talk to me".
        $said = strtolower((string) preg_replace('/\s+/', ' ', $this->text.' '.$this->bounceDiagnostic));

        return Str::contains($said, self::CONNECT_REFUSAL_MARKERS);
    }

    /**
     * Our own mail server refused to hand the letter over (5.7.4: it requires
     * TLS and the receiver offers none). Nothing is wrong with the recipient.
     */
    public function isOwnServerRefusal(): bool
    {
        return $this->kind === 'bounce'
            && ((string) $this->bounceStatus === '5.7.4' || str_contains(strtolower($this->diagnosticText()), 'tls is required'));
    }

    /** Diagnostic-Code of the DSN, else the human part (Microsoft puts the details there). */
    private function diagnosticText(): string
    {
        return (string) ($this->bounceDiagnostic ?? $this->text);
    }

    /** The address itself is dead (no such user/domain, mailbox disabled): the only bounces that mark a contact invalid. */
    public function isAddressBounce(): bool
    {
        $status = (string) $this->bounceStatus;

        return $this->kind === 'bounce' && (str_starts_with($status, '5.1.') || in_array($status, ['5.2.1', '5.4.4'], true));
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string} failed recipient, status, original Message-ID, diagnostic, remote MTA host */
    private static function dsn(Message $m): array
    {
        $isReport = str_contains(strtolower((string) $m->getHeaderValue('Content-Type')), 'report-type=delivery-status');
        $status = null;
        $recipient = null;
        $original = null;
        $diagnostic = null;
        $remoteMta = null;

        foreach ($m->getAllParts() as $part) {
            $type = strtolower($part->getContentType());

            if ($type === 'message/delivery-status') {
                $content = (string) $part->getContent();
                if (preg_match('/^Status:\s*([245]\.\d{1,3}\.\d{1,3})/mi', $content, $s)) {
                    $status = $s[1];
                }
                if (preg_match('/^(?:Final|Original)-Recipient:\s*rfc822;\s*<?([^\s>]+@[^\s>]+)>?/mi', $content, $r)) {
                    $recipient = strtolower($r[1]);
                }
                // May be folded over several lines (continuation lines start with whitespace).
                if (preg_match('/^Diagnostic-Code:\s*(?:[a-z-]+;\s*)?(.+(?:\R[ \t].+)*)/mi', $content, $d)) {
                    $diagnostic = mb_substr(trim((string) preg_replace('/\s+/', ' ', $d[1])), 0, 1000);
                }
                // The host that answered: "Remote-MTA: dns; mx0a-00123401.pphosted.com".
                if (preg_match('/^Remote-MTA:\s*dns;\s*\[?([a-z0-9.-]+)\]?/mi', $content, $h)) {
                    $remoteMta = strtolower(rtrim($h[1], '.'));
                }
            }

            if (in_array($type, ['text/rfc822-headers', 'message/rfc822'], true)
                && preg_match('/^Message-ID:\s*<([^>]+)>/mi', (string) $part->getContent(), $o)) {
                $original = $o[1];
            }
        }

        return $isReport || $status !== null ? [$recipient, $status ?? '5.0.0', $original, $diagnostic, $remoteMta] : [null, null, null, null, null];
    }

    private static function isAutoReply(Message $m, string $subject): bool
    {
        $auto = strtolower((string) $m->getHeaderValue('Auto-Submitted'));
        $precedence = strtolower((string) $m->getHeaderValue('Precedence'));

        return ($auto !== '' && $auto !== 'no')
            || $m->getHeaderValue('X-Autoreply') !== null
            || $m->getHeaderValue('X-Autorespond') !== null
            || in_array($precedence, ['auto_reply', 'bulk', 'junk'], true)
            || Str::startsWith(strtolower(trim($subject)), self::AUTO_SUBJECT_PREFIXES);
    }

    /**
     * Only the part the person wrote: quoted history below would contain our
     * own footer's "unsubscribe" link. Our unsubscribe URL is removed as well,
     * for replies that quote the letter without quote markers (e.g. Outlook
     * in another language: "Von: …" instead of "From: …"); the footer labels
     * themselves avoid the phrases below (LetterLabels).
     */
    private static function asksToUnsubscribe(string $subject, string $text): bool
    {
        $own = strtolower($subject."\n".self::withoutOwnLinks(self::withoutQuote($text)));

        return Str::contains($own, self::UNSUBSCRIBE_PHRASES);
    }

    /**
     * Removes exactly our own unsubscribe URLs and nothing next to them, so
     * "unsubscribe:https://…" still reads as an opt-out. The URL may be
     * hard-wrapped by the replier's client (a line break plus indentation or
     * "> " anywhere inside it); such a URL is removed as a whole, so a lone
     * "unsubscribe" fragment of it cannot read as an opt-out either.
     */
    private static function withoutOwnLinks(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return (string) preg_replace(self::ownUnsubscribeUrl(), ' ', $text);
    }

    /**
     * https://<host>/…/outreach/unsubscribe/<uuid|preview>[?signature=<64 hex>]
     * (URL::signedRoute of `api.outreach.unsubscribe`), with an optional soft
     * line break between any two characters. Fixed-length id and signature:
     * the match can never run into the words that follow.
     */
    private static function ownUnsubscribeUrl(): string
    {
        static $pattern = null;

        if ($pattern === null) {
            $soft = '(?:\n[ \t>]*)?';
            $literal = fn (string $s): string => implode($soft, array_map(fn (string $c): string => preg_quote($c, '~'), str_split($s)));
            $run = fn (string $class, int $length): string => "(?:{$class}{$soft}){".($length - 1)."}{$class}";

            $pattern = '~'.$literal('http').'(?:'.$soft.'s)?'.$soft.$literal('://').$soft
                .'(?:[a-z0-9._\~%:/-]'.$soft.')*?'.$literal('/outreach/unsubscribe/').$soft
                .'(?:'.$run('[0-9a-f-]', 36).'|'.$literal('preview').')'
                .'(?:'.$soft.$literal('?signature=').$soft.$run('[0-9a-f]', 64).')?~i';
        }

        return $pattern;
    }

    private static function withoutQuote(string $text): string
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*>/', $line) || preg_match('/^(On .+ wrote:|-----Original Message-----|From: .+@.+)$/i', trim($line))) {
                break;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /** @return array<int, string> */
    private static function ids(string $value): array
    {
        preg_match_all('/<([^>\s]+)>/', $value, $m);

        return array_values(array_unique($m[1]));
    }

    private static function bareId(?string $value): ?string
    {
        $v = trim((string) $value, " <>\t\r\n");

        return $v === '' ? null : $v;
    }

    private static function date(?string $value): Carbon
    {
        try {
            return $value ? Carbon::parse($value) : Carbon::now();
        } catch (Throwable) {
            return Carbon::now();
        }
    }
}
