<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads a company's own website as plain text for fact extraction
 * (spec 2026-09-29 §5): https only on the company's domain and subdomains,
 * public IPs only (pinned, so DNS cannot change between check and request),
 * at most 3 redirects on the same site, small bodies, HTML only.
 */
final class WebsiteReader
{
    public const MAX_BYTES = 800_000;

    public const TEXT_CHARS = 6000;

    /** Less readable text than this is not worth a model call. */
    public const MIN_TEXT = 200;

    private const TIMEOUT = 12;

    private const MAX_REDIRECTS = 3;

    private const ABOUT = '~/(about|about-us|company|uber-uns|ueber-uns|o-nas|o-kompanii|hakkimizda|haqqimizda)(/|\.|$)~iu';

    /** Ranges filter_var does not refuse on its own. */
    private const EXTRA_BLOCKED_V4 = ['100.64.0.0/10', '198.18.0.0/15', '192.0.0.0/24'];

    public function __construct(private readonly HostResolver $resolver) {}

    /** @return array{url: string, text: string}|null null = no usable website */
    public function read(string $domain): ?array
    {
        $domain = strtolower(trim($domain));
        if (preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
            return null;
        }

        foreach (["https://{$domain}/", "https://www.{$domain}/"] as $start) {
            $home = $this->fetch($start, $domain);
            if ($home === null) {
                continue;
            }
            $text = $this->text($home['html']);
            $about = $this->aboutUrl($home['html'], $home['url'], $domain);
            if ($about !== null && ($page = $this->fetch($about, $domain)) !== null) {
                $text = trim($text.' '.$this->text($page['html']));
            }
            $text = mb_substr($text, 0, self::TEXT_CHARS);

            return mb_strlen($text) >= self::MIN_TEXT ? ['url' => $home['url'], 'text' => $text] : null;
        }

        return null;
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            foreach (self::EXTRA_BLOCKED_V4 as $cidr) {
                [$net, $bits] = explode('/', $cidr);
                $mask = -1 << (32 - (int) $bits);
                if ((ip2long($ip) & $mask) === (ip2long($net) & $mask)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array{url: string, html: string}|null */
    private function fetch(string $url, string $domain): ?array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (! in_array($scheme, ['https', 'http'], true) || ! $this->sameSite($host, $domain)
                || (isset($parts['port']) && ! in_array((int) $parts['port'], [80, 443], true))) {
                return null;
            }
            $ip = $this->publicIp($host);
            if ($ip === null) {
                return null;
            }
            $port = $scheme === 'https' ? 443 : 80;

            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]],
                    'on_headers' => static function ($r): void {
                        if ((int) $r->getHeaderLine('Content-Length') > self::MAX_BYTES * 4) {
                            throw new RuntimeException('response too large');
                        }
                    },
                ])
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; KhorezmInvestBot/1.0)', 'Accept' => 'text/html'])
                    ->connectTimeout(6)
                    ->timeout(self::TIMEOUT)
                    ->get($url);
            } catch (ConnectionException|RequestException|RuntimeException) {
                return null;
            }

            if ($response->redirect()) {
                $location = trim((string) $response->header('Location'));
                if ($location === '') {
                    return null;
                }
                $url = $this->absolute($location, $url);

                continue;
            }
            if (! $response->successful()) {
                return null;
            }
            $type = strtolower((string) $response->header('Content-Type'));
            if ($type !== '' && ! str_contains($type, 'html')) {
                return null;
            }

            return ['url' => $url, 'html' => substr($response->body(), 0, self::MAX_BYTES)];
        }

        return null;
    }

    private function sameSite(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.'.$domain);
    }

    private function publicIp(string $host): ?string
    {
        $ips = $this->resolver->resolve($host);
        if ($ips === []) {
            return null;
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
        $html = preg_replace('~<(script|style|noscript|svg|nav|footer|form|iframe|header)\b[^>]*>.*?</\1\s*>~is', ' ', $html) ?? '';
        $html = preg_replace('~<(br|/p|/div|/li|/h[1-6]|/section|/article|/td)\b[^>]*>~i', '$0 ', $html) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function aboutUrl(string $html, string $base, string $domain): ?string
    {
        preg_match_all('~<a\b[^>]*\bhref\s*=\s*["\']([^"\'#]+)["\']~i', $html, $m);
        foreach ($m[1] as $href) {
            $url = $this->absolute(html_entity_decode($href), $base);
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($this->sameSite($host, $domain) && preg_match(self::ABOUT, (string) parse_url($url, PHP_URL_PATH)) === 1) {
                return $url;
            }
        }

        return null;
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
