<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * Fetches OpenSanctions files: https only, host data.opensanctions.org only, redirects followed by hand and only
 * within that host (the "latest" URLs answer 307 to a versioned artifact). Bodies are streamed in chunks so the
 * size cap and the overall deadline hold whatever the server declares.
 */
final class SanctionsDownloader
{
    public const HOST = 'data.opensanctions.org';

    private const MAX_REDIRECTS = 3;

    private const CHUNK_BYTES = 1024 * 1024;

    private const CONNECT_TIMEOUT = 20;

    /** A read that receives nothing for this long has stalled. */
    private const READ_TIMEOUT = 60;

    private const JSON_MAX_BYTES = 1024 * 1024;

    private const JSON_TIMEOUT = 60;

    /** A URL the downloader may request: https://data.opensanctions.org/..., no other port, no credentials. */
    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === self::HOST
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && (int) ($parts['port'] ?? 443) === 443;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SanctionsDataUnavailable
     */
    public function json(string $url): array
    {
        $deadline = microtime(true) + self::JSON_TIMEOUT;
        $body = $this->open($url, $deadline);
        try {
            $raw = '';
            while (! $body->eof() && strlen($raw) <= self::JSON_MAX_BYTES) {
                if (microtime(true) > $deadline) {
                    throw new SanctionsDataUnavailable("{$url} not read within ".self::JSON_TIMEOUT.' s');
                }
                $raw .= $body->read(self::CHUNK_BYTES);
            }
        } catch (Throwable $e) {
            throw $e instanceof SanctionsDataUnavailable ? $e : new SanctionsDataUnavailable('read '.$url.': '.$e->getMessage(), previous: $e);
        } finally {
            $body->close();
        }
        if (strlen($raw) > self::JSON_MAX_BYTES) {
            throw new SanctionsDataUnavailable("{$url} is larger than ".self::JSON_MAX_BYTES.' bytes');
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SanctionsDataUnavailable("{$url} is not JSON", previous: $e);
        }

        return is_array($data) ? $data : throw new SanctionsDataUnavailable("{$url} is not a JSON object");
    }

    /**
     * Streams the body to $path. On any failure the partial file is removed.
     *
     * @return int bytes written
     *
     * @throws SanctionsDataUnavailable
     */
    public function toFile(string $url, string $path, int $maxBytes, int $timeoutSeconds): int
    {
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        $body = $this->open($url, $deadline);
        $out = @fopen($path, 'wb');
        if ($out === false) {
            $body->close();
            throw new SanctionsDataUnavailable('cannot write '.basename($path));
        }
        $bytes = 0;
        try {
            while (! $body->eof()) {
                if (microtime(true) > $deadline) {
                    throw new SanctionsDataUnavailable("download not finished within {$timeoutSeconds} s");
                }
                $chunk = $body->read(self::CHUNK_BYTES);
                $bytes += strlen($chunk);
                if ($bytes > $maxBytes) {
                    throw new SanctionsDataUnavailable("the file is larger than the cap of {$maxBytes} bytes");
                }
                if ($chunk !== '' && fwrite($out, $chunk) === false) {
                    throw new SanctionsDataUnavailable('cannot write '.basename($path));
                }
            }
        } catch (Throwable $e) {
            fclose($out);
            @unlink($path);
            throw $e instanceof SanctionsDataUnavailable ? $e : new SanctionsDataUnavailable('download: '.$e->getMessage(), previous: $e);
        } finally {
            $body->close();
        }
        fclose($out);

        return $bytes;
    }

    /**
     * @throws SanctionsDataUnavailable
     */
    private function open(string $url, float $deadline): StreamInterface
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! self::allowed($url)) {
                throw new SanctionsDataUnavailable("refused URL {$url}: only https://".self::HOST.' is fetched');
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new SanctionsDataUnavailable("{$url} not reached in time");
            }
            try {
                $response = Http::withoutRedirecting()
                    ->withOptions(['stream' => true, 'read_timeout' => min(self::READ_TIMEOUT, $left)])
                    ->withHeaders(['User-Agent' => 'XorazmOutreachCRM/1.0 (sanctions screening)'])
                    ->connectTimeout(min(self::CONNECT_TIMEOUT, $left))
                    ->timeout(min(self::READ_TIMEOUT, $left))
                    ->get($url);
            } catch (ConnectionException $e) {
                throw new SanctionsDataUnavailable('connect '.$url.': '.mb_substr($e->getMessage(), 0, 150), previous: $e);
            }
            if ($response->redirect()) {
                $response->toPsrResponse()->getBody()->close();
                $url = self::absolute(trim((string) $response->header('Location')));

                continue;
            }
            if ($response->status() !== 200) {
                $response->toPsrResponse()->getBody()->close();
                throw new SanctionsDataUnavailable("HTTP {$response->status()} from {$url}");
            }

            return $response->toPsrResponse()->getBody();
        }

        throw new SanctionsDataUnavailable('more than '.self::MAX_REDIRECTS.' redirects');
    }

    /** A Location on the same host may be a path; anything else is checked as it stands. */
    private static function absolute(string $location): string
    {
        return str_starts_with($location, '/') && ! str_starts_with($location, '//') ? 'https://'.self::HOST.$location : $location;
    }
}
