<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Closure;
use GuzzleHttp\Exception\RequestException as TransferFailed;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Reads a company's own website as plain text for fact extraction
 * (spec 2026-09-29 §5). A read starts on https and never leaves the site:
 * only the company's domain and its subdomains, only on the scheme's default
 * port, and http only where a same-site redirect or about link leads. Every
 * resolved IP must be public; the checked IP is pinned (DNS cannot change
 * between check and request) and the connected IP is verified afterwards.
 * At most 3 redirects, MAX_BYTES per response, 12 s per request, 30 s per
 * read, HTML only.
 *
 * Two kinds of failure (final review I3): a content outcome (4xx, not HTML,
 * too little text, refused by the rules above) is null, the site is not
 * usable; a network failure (DNS, connect, timeout or the read's deadline,
 * HTTP 5xx, a cURL error) throws SiteUnreachable, the site may be fine and is
 * read again later. A read is a network failure only when neither the https
 * home nor the www home gave a content outcome.
 *
 * A certificate cURL cannot verify (error 60: mostly a server that leaves out its intermediate certificate, which
 * browsers fetch by themselves) is read once more without certificate verification (owner decision 2026-10-04):
 * only public facts for a letter a person approves are read, and the pinned public IP is still checked.
 */
final class WebsiteReader
{
    public const MAX_BYTES = 800_000;

    public const TEXT_CHARS = 6000;

    /** Less readable text than this is not worth a model call. */
    public const MIN_TEXT = 200;

    private const TIMEOUT = 12;

    private const CONNECT_TIMEOUT = 6;

    /** Seconds for all requests of one read() together. */
    private const DEADLINE = 30;

    private const MAX_REDIRECTS = 3;

    private const DEFAULT_PORTS = ['https' => 443, 'http' => 80];

    /** cURL's "peer certificate cannot be authenticated with given CA certificates". */
    private const CERT_UNVERIFIED = 'cURL error 60:';

    private const CHUNK = 65536;

    private const ABOUT = '~/(about|about-us|company|uber-uns|ueber-uns|o-nas|o-kompanii|hakkimizda|haqqimizda)(/|\.|$)~iu';

    /** Contact pages read for the email search, besides the home page. */
    public const CONTACT_PAGES = 2;

    /**
     * Contact-like links for contactPages(), matched on linkSlug() of the path and query or of the link text
     * (contact, contacts, contact-us, kontakt, kontakte, kontakty, iletisim, iletişim, bize-ulasin, impressum,
     * imprint, legal-notice).
     */
    private const CONTACT_LINK = '~(?:^|[^a-z0-9])(?:contacts?|kontakt[ey]?|iletisim|bize-ulasin|impressum|imprint|legal-notice)(?:[^a-z0-9]|$)~';

    /** About links (about, about-us): read when fewer contact-like links are found. */
    private const ABOUT_LINK = '~(?:^|[^a-z0-9])about(?:[^a-z0-9]|$)~';

    /** IPv4 ranges refused on top of filter_var's flags (multicast included). */
    private const EXTRA_BLOCKED_V4 = ['100.64.0.0/10', '198.18.0.0/15', '192.0.0.0/24', '224.0.0.0/4'];

    /** IPv6 prefixes that lead to IPv4 (NAT64, IPv4-compatible) or are multicast. */
    private const BLOCKED_V6 = ['64:ff9b::/96', '64:ff9b:1::/48', '::/96', 'ff00::/8'];

    private readonly Closure $transport;

    /** @param  callable|null  $curl  the cURL handler under the transport; tests pass a stand-in */
    public function __construct(private readonly HostResolver $resolver, ?callable $curl = null)
    {
        $this->transport = self::transport($curl ?? new CurlHandler);
    }

    /**
     * @param  int  $minText  less text than this is not a usable website (the canary check accepts any text)
     * @return array{url: string, text: string}|null null = no usable website (a content outcome)
     *
     * @throws SiteUnreachable a network failure on both starts: nothing is known about the site yet
     */
    public function read(string $domain, int $minText = self::MIN_TEXT): ?array
    {
        $domain = strtolower(trim($domain));
        if (! self::isDomain($domain)) {
            return null;
        }
        $deadline = Carbon::now()->getTimestampMs() + self::DEADLINE * 1000;
        $home = $this->home($domain, $deadline, forContacts: false);
        if ($home instanceof SiteRead) {
            return null;
        }
        $text = $this->text($home['html']);
        $about = $this->aboutUrl($home['html'], $home['url'], $domain);
        if ($about !== null && ($page = $this->optionalPage($about, $domain, $deadline)) !== null) {
            $text = trim($text.' '.$this->text($page['html']));
        }
        $text = mb_substr($text, 0, self::TEXT_CHARS);

        return $text !== '' && mb_strlen($text) >= $minText ? ['url' => $home['url'], 'text' => $text] : null;
    }

    /**
     * The raw HTML of the home page and of up to CONTACT_PAGES contact pages it links to, for the email search
     * (ContactFinder), and why the site could not be read when it could not. Contact-like links (CONTACT_LINK, in
     * the path or the link text) come first, about links (ABOUT_LINK) fill the rest. Same rules and one DEADLINE
     * as read(), with one difference: a page larger than MAX_BYTES is not refused but read up to MAX_BYTES (the
     * download still stops at the cap), since an address is usually near the top. A contact page that cannot be
     * read is left out. A home page without text still comes back (Thin): an address may be all it has.
     *
     * @throws SiteUnreachable a network failure on both starts
     */
    public function contactPages(string $domain): SiteRead
    {
        $domain = strtolower(trim($domain));
        if (! self::isDomain($domain)) {
            return SiteRead::refused(PageStatus::Refused);
        }
        $deadline = Carbon::now()->getTimestampMs() + self::DEADLINE * 1000;
        $home = $this->home($domain, $deadline, forContacts: true);
        if ($home instanceof SiteRead) {
            return $home;
        }
        $pages = [['url' => $home['url'], 'html' => $home['html']]];
        foreach ($this->contactUrls($home['html'], $home['url'], $domain) as $url) {
            if (($page = $this->optionalPage($url, $domain, $deadline, keepCapped: true)) !== null) {
                $pages[] = $page;
            }
        }
        $status = match (true) {
            $home['capped'] => PageStatus::TooLarge,
            mb_strlen($this->text($home['html'])) < self::MIN_TEXT => PageStatus::Thin,
            default => PageStatus::Ok,
        };

        return SiteRead::pages($status, $pages);
    }

    /**
     * The home page: https on the domain, then on www. A page on either wins. Otherwise an answer of the far side
     * (4xx, not HTML, an off-site redirect, a rules refusal; the apex's first) is the outcome; then a network failure
     * on both is SiteUnreachable. For the contact search, what only our resolver said comes last: a host resolving
     * only to non-public addresses (NonPublic), then a host that resolves on neither start (NoDns). For read() both
     * stay what they were: a non-public address is a refusal like the others, no DNS a SiteUnreachable.
     *
     * @return array{url: string, html: string, capped: bool}|SiteRead
     *
     * @throws SiteUnreachable
     */
    private function home(string $domain, int $deadline, bool $forContacts): array|SiteRead
    {
        $refusal = null;
        $nonPublic = null;
        $unreachable = null;
        foreach (["https://{$domain}/", "https://www.{$domain}/"] as $start) {
            try {
                $home = $this->fetch($start, $domain, $deadline, keepCapped: $forContacts);
            } catch (HostNotFound $e) {
                if (! $forContacts) {
                    $unreachable ??= $e;
                }

                continue;
            } catch (SiteUnreachable $e) {
                $unreachable ??= $e; // the apex failure is the reason; many sites have no www record at all

                continue;
            }
            if (is_array($home)) {
                return $home;
            }
            if ($forContacts && $home->status === PageStatus::NonPublic) {
                $nonPublic ??= $home;
            } else {
                $refusal ??= $home;
            }
        }

        if ($refusal !== null) {
            return $refusal;
        }
        if ($unreachable !== null) {
            throw $unreachable;
        }

        return $nonPublic ?? SiteRead::refused(PageStatus::NoDns); // only for the contact search
    }

    /** A bare lowercase hostname: no scheme, path, port or userinfo. */
    public static function isDomain(string $domain): bool
    {
        return preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) === 1;
    }

    public static function isPublic(string $ip): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }
        $blocked = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? self::EXTRA_BLOCKED_V4 : self::BLOCKED_V6;
        foreach ($blocked as $prefix) {
            if (self::inPrefix($ip, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The transport of site reads: cURL, never Guzzle's stream handler (it
     * ignores CURLOPT_RESOLVE, so the pin), downloading into a CappedSink.
     * When a page is longer than MAX_BYTES the sink refuses the rest, cURL
     * stops, and the response with its first MAX_BYTES is kept.
     */
    public static function transport(callable $curl): Closure
    {
        return static function (RequestInterface $request, array $options) use ($curl): PromiseInterface {
            $sink = new CappedSink(self::MAX_BYTES);

            return $curl($request, array_replace($options, ['sink' => $sink]))->then(
                null,
                static function (mixed $reason) use ($sink): mixed {
                    $stoppedByCap = $sink->truncated() && $reason instanceof TransferFailed && $reason->hasResponse()
                        && ($reason->getHandlerContext()['errno'] ?? null) === CURLE_WRITE_ERROR;
                    if (! $stoppedByCap) {
                        return Create::rejectionFor($reason);
                    }
                    $sink->rewind();

                    return $reason->getResponse();
                },
            );
        };
    }

    /**
     * An about or contact page only adds to the home page: when it cannot be reached, it is left out.
     *
     * @return array{url: string, html: string}|null
     */
    private function optionalPage(string $url, string $domain, int $deadline, bool $keepCapped = false): ?array
    {
        try {
            $page = $this->fetch($url, $domain, $deadline, $keepCapped);
        } catch (SiteUnreachable) {
            return null;
        }

        return is_array($page) ? ['url' => $page['url'], 'html' => $page['html']] : null;
    }

    /**
     * @param  bool  $keepCapped  read a page larger than MAX_BYTES up to MAX_BYTES instead of refusing it
     * @return array{url: string, html: string, capped: bool}|SiteRead a page, or why there is none
     *
     * @throws SiteUnreachable
     */
    private function fetch(string $url, string $domain, int $deadline, bool $keepCapped = false): array|SiteRead
    {
        $redirect = null; // the status of the last redirect: a refusal after it came after an answer
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->target($url, $domain);
            if ($target instanceof SiteRead) {
                return $target->status === PageStatus::Refused && $redirect !== null
                    ? SiteRead::refused(PageStatus::Refused, $redirect)
                    : $target;
            }
            $response = $this->request($target, $deadline, $keepCapped);
            if ($response instanceof SiteRead) {
                return $response;
            }
            if ($response->serverError()) {
                throw new SiteUnreachable("HTTP {$response->status()} from {$target['host']}");
            }
            if (! $response->redirect()) {
                return $this->page($response, $target['url'], $keepCapped);
            }
            $redirect = $response->status();
            $location = trim((string) $response->header('Location'));
            if ($location === '') {
                return SiteRead::refused(PageStatus::Refused, $redirect);
            }
            $url = $this->absolute($location, $target['url']);
        }

        return SiteRead::refused(PageStatus::Refused, $redirect); // more redirects than MAX_REDIRECTS
    }

    /**
     * What to request: the URL rebuilt from its checked parts (so the request
     * goes exactly where the checks looked) and the public IP to pin. A valid
     * host outside the site is MovedOffSite (named, never requested).
     *
     * @return array{url: string, host: string, port: int, ip: string}|SiteRead
     *
     * @throws HostNotFound the host does not resolve
     */
    private function target(string $url, string $domain): array|SiteRead
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = self::DEFAULT_PORTS[$scheme] ?? null;
        if ($port === null || (int) ($parts['port'] ?? $port) !== $port || ! self::isDomain($host)) {
            return SiteRead::refused(PageStatus::Refused);
        }
        if (! $this->sameSite($host, $domain)) {
            return SiteRead::refused(PageStatus::MovedOffSite, movedTo: $host);
        }
        $ip = $this->publicIp($host);
        if ($ip === null) {
            return SiteRead::refused(PageStatus::NonPublic);
        }
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return ['url' => "{$scheme}://{$host}".($parts['path'] ?? '/').$query, 'host' => $host, 'port' => $port, 'ip' => $ip];
    }

    /**
     * @param  array{url: string, host: string, port: int, ip: string}  $target
     * @param  bool  $keepCapped  a declared length above MAX_BYTES is downloaded up to the cap instead of refused
     * @return Response|SiteRead a SiteRead = refused (size cap, a 4xx the client raised, pin, malformed URL)
     *
     * @throws SiteUnreachable
     */
    private function request(array $target, int $deadline, bool $keepCapped = false): Response|SiteRead
    {
        $left = ($deadline - Carbon::now()->getTimestampMs()) / 1000;
        if ($left <= 0) {
            throw new SiteUnreachable("deadline: {$target['host']} not reached within ".self::DEADLINE.' s');
        }
        $pin = str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'];
        $connected = null;

        try {
            try {
                $response = $this->send($target, $pin, $left, $keepCapped, $connected, verify: true);
            } catch (ConnectionException $e) {
                if (! str_contains($e->getMessage(), self::CERT_UNVERIFIED)) {
                    throw $e;
                }
                Log::info('outreach.pipeline.site_cert_unverified', ['host' => $target['host'], 'error' => mb_substr($e->getMessage(), 0, 150)]);
                $response = $this->send($target, $pin, $left, $keepCapped, $connected, verify: false);
            }
        } catch (ConnectionException|RequestException $e) {
            // cURL and the client wrap our own size refusal as a transfer error: that one is not the network.
            if (self::causedBy($e, ResponseTooLarge::class)) {
                return SiteRead::refused(PageStatus::TooLarge);
            }
            if ($e instanceof RequestException && ! $e->response->serverError()) {
                return SiteRead::refused(PageStatus::forHttp($e->response->status()), $e->response->status());
            }
            throw new SiteUnreachable('connect: '.mb_substr($e->getMessage(), 0, 150), previous: $e);
        } catch (RuntimeException|MalformedUriException) {
            return SiteRead::refused(PageStatus::Refused);
        }

        return self::pinHeld($connected, $target['ip']) ? $response : SiteRead::refused(PageStatus::Refused);
    }

    /**
     * One request to the pinned IP. `verify: false` only for the second try after CERT_UNVERIFIED (see the class).
     *
     * @param  array{url: string, host: string, port: int, ip: string}  $target
     */
    private function send(array $target, string $pin, float $left, bool $keepCapped, ?string &$connected, bool $verify): Response
    {
        return Http::setHandler($this->transport)
            ->withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                'verify' => $verify,
                'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$pin}"]],
                'on_headers' => static function (MessageInterface $headers) use ($keepCapped): void {
                    // Kept or not, the CappedSink never takes more than MAX_BYTES.
                    if (! $keepCapped && self::declaredTooLarge($headers)) {
                        throw new ResponseTooLarge('response too large');
                    }
                },
                'on_stats' => static function (TransferStats $stats) use (&$connected): void {
                    $ip = $stats->getHandlerStat('primary_ip');
                    $connected = is_string($ip) ? $ip : null;
                },
            ])
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; KhorezmInvestBot/1.0)', 'Accept' => 'text/html'])
            ->connectTimeout(min(self::CONNECT_TIMEOUT, $left))
            ->timeout(min(self::TIMEOUT, $left))
            ->get($target['url']);
    }

    /** @param  class-string<Throwable>  $class */
    private static function causedBy(Throwable $e, string $class): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  bool  $keepCapped  a page above MAX_BYTES is kept (its first MAX_BYTES) instead of refused
     * @return array{url: string, html: string, capped: bool}|SiteRead capped = only the first MAX_BYTES were read
     */
    private function page(Response $response, string $url, bool $keepCapped = false): array|SiteRead
    {
        $message = $response->toPsrResponse();
        if (! $response->successful()) {
            return SiteRead::refused(PageStatus::forHttp($response->status()), $response->status());
        }
        $declaredTooLarge = self::declaredTooLarge($message);
        if ($declaredTooLarge && ! $keepCapped) {
            return SiteRead::refused(PageStatus::TooLarge);
        }
        $type = strtolower($message->getHeaderLine('Content-Type'));
        if ($type !== '' && ! str_contains($type, 'html')) {
            return SiteRead::refused(PageStatus::NotHtml);
        }
        $html = self::readCapped($message->getBody());

        return ['url' => $url, 'html' => $html, 'capped' => $declaredTooLarge || strlen($html) >= self::MAX_BYTES];
    }

    /** Checked on the headers (before any body) and again on the response. */
    private static function declaredTooLarge(MessageInterface $message): bool
    {
        return (int) $message->getHeaderLine('Content-Length') > self::MAX_BYTES;
    }

    /** The body up to MAX_BYTES, read in chunks: never more is held in memory. */
    private static function readCapped(StreamInterface $body): string
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $html = '';
        while (strlen($html) < self::MAX_BYTES && ! $body->eof()) {
            $chunk = $body->read(min(self::CHUNK, self::MAX_BYTES - strlen($html)));
            if ($chunk === '') {
                break;
            }
            $html .= $chunk;
        }

        return $html;
    }

    /** Whether the connection went to the pinned IP; true when the transport reported none. */
    private static function pinHeld(?string $connected, string $pinned): bool
    {
        if ($connected === null || $connected === '') {
            return true;
        }
        $actual = inet_pton(trim($connected, '[]'));

        return $actual !== false && $actual === inet_pton(trim($pinned, '[]'));
    }

    /** Whether $ip lies in $prefix ("address/bits", same family), compared on inet_pton bytes. */
    private static function inPrefix(string $ip, string $prefix): bool
    {
        [$net, $bits] = explode('/', $prefix);
        $address = inet_pton($ip);
        $network = inet_pton($net);
        if ($address === false || $network === false || strlen($address) !== strlen($network)) {
            return false;
        }
        $whole = intdiv((int) $bits, 8);
        if (strncmp($address, $network, $whole) !== 0) {
            return false;
        }
        $rest = (int) $bits % 8;
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return $rest === 0 || (ord($address[$whole]) & $mask) === (ord($network[$whole]) & $mask);
    }

    private function sameSite(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.'.$domain);
    }

    /** @throws HostNotFound the host does not resolve (a DNS failure reads the same) */
    private function publicIp(string $host): ?string
    {
        $ips = $this->resolver->resolve($host);
        if ($ips === []) {
            throw new HostNotFound("dns: {$host} does not resolve");
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return null;
            }
        }

        return $ips[0];
    }

    private function text(string $html): string
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1251, Windows-1252, ISO-8859-9, ISO-8859-1');
        }
        $clean = preg_replace('~<(script|style|noscript|svg|nav|footer|form|iframe|header)\b[^>]*>.*?</\1\s*>~is', ' ', $html);
        $clean = $clean === null ? null : preg_replace('~<(br|/p|/div|/li|/h[1-6]|/section|/article|/td)\b[^>]*>~i', '$0 ', $clean);
        // A PCRE limit (null) falls back to plain tag stripping, not to an empty page.
        $text = html_entity_decode(strip_tags($clean ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function aboutUrl(string $html, string $base, string $domain): ?string
    {
        preg_match_all('~<a\b[^>]*\bhref\s*=\s*["\']([^"\'#]+)["\']~i', $html, $m);
        foreach ($m[1] ?? [] as $href) {
            $url = $this->absolute(html_entity_decode($href), $base);
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($this->sameSite($host, $domain) && preg_match(self::ABOUT, (string) parse_url($url, PHP_URL_PATH)) === 1) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Same-site links of the home page to read for the email search: contact-like first, then about, in page
     * order, at most CONTACT_PAGES, never the home page itself.
     *
     * @return array<int, string>
     */
    private function contactUrls(string $html, string $base, string $domain): array
    {
        if (preg_match_all('~<a\b([^>]*)>(.*?)</a\s*>~is', $html, $links, PREG_SET_ORDER) === false) {
            return []; // a PCRE limit: the home page alone is searched
        }
        $found = [self::CONTACT_LINK => [], self::ABOUT_LINK => []];
        foreach ($links as [, $attributes, $label]) {
            if (preg_match('~\bhref\s*=\s*["\']([^"\']*)["\']~i', $attributes, $m) !== 1) {
                continue;
            }
            $href = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            // Only http(s) and relative links: mailto:, tel:, skype:, viber:, ftp: ... would become same-site junk URLs.
            $otherScheme = preg_match('~^[a-z][a-z0-9+.\-]*:~i', $href) === 1 && preg_match('~^https?://~i', $href) !== 1;
            if ($href === '' || str_starts_with($href, '#') || $otherScheme) {
                continue;
            }
            $url = preg_replace('~#.*$~', '', $this->absolute($href, $base)) ?? '';
            $parts = parse_url($url) ?: [];
            if (rtrim($url, '/') === rtrim($base, '/') || ! $this->sameSite(strtolower((string) ($parts['host'] ?? '')), $domain)) {
                continue;
            }
            $where = self::linkSlug(rawurldecode(($parts['path'] ?? '').'?'.($parts['query'] ?? ''))).' '.self::linkSlug(strip_tags($label));
            foreach (array_keys($found) as $pattern) {
                if (preg_match($pattern, $where) === 1) {
                    $found[$pattern][$url] = true;

                    break;
                }
            }
        }

        return array_slice(array_keys($found[self::CONTACT_LINK] + $found[self::ABOUT_LINK]), 0, self::CONTACT_PAGES);
    }

    /** "İletişim & Bize Ulaşın" → "iletisim-&-bize-ulasin": lowercase, Turkish letters in ASCII, spaces as dashes. */
    private static function linkSlug(string $text): string
    {
        $text = mb_strtolower(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = strtr($text, ["\u{0307}" => '', 'ş' => 's', 'ı' => 'i', 'ç' => 'c', 'ğ' => 'g', 'ö' => 'o', 'ü' => 'u']);

        return preg_replace('~[\s_]+~u', '-', trim($text)) ?? $text;
    }

    private function absolute(string $href, string $base): string
    {
        if (preg_match('~^https?://~i', $href) === 1) {
            return $href;
        }
        $b = parse_url($base);
        $scheme = $b['scheme'] ?? 'https';
        if (str_starts_with($href, '//')) {
            return $scheme.':'.$href;
        }
        $origin = $scheme.'://'.($b['host'] ?? '');
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }

        return $origin.preg_replace('~/[^/]*$~', '/', $b['path'] ?? '/').$href;
    }
}
