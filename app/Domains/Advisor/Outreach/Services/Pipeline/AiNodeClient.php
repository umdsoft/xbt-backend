<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Client of the AI-node's outreach endpoints (ai-node outreach/router.py).
 * Every field is cut to the node's request limits before sending. A request
 * the node refuses (422) throws AiNodeRejected: skip that company. Any other
 * failure to get a usable answer throws AiNodeUnavailable: the pipeline then
 * stops the run without changing anything and tries again later.
 */
final class AiNodeClient
{
    /** Request limits of the node (characters; FACTS = items). */
    private const COMPANY = 200;

    private const DOMAIN = 255;

    private const TEXT = 20_000;

    private const WHAT_THEY_DO = 400;

    private const FACT = 160;

    private const FACTS = 3;

    private const CITY = 120;

    /** Seconds for the /health call (connect, total). */
    private const HEALTH_CONNECT = 3;

    private const HEALTH_TIMEOUT = 20;

    public function __construct(private readonly PipelineHealth $health) {}

    /**
     * brand_name is the name the company uses on its own site; '' when the node gives none (older nodes do not).
     *
     * @return array{what_they_do: string, facts: array<int, string>, enough: bool, brand_name: string, model: string}
     */
    public function facts(string $company, string $domain, string $text): array
    {
        $out = $this->post('/outreach/facts', [
            'company' => self::company($company),
            'domain' => mb_substr(trim($domain), 0, self::DOMAIN),
            'text' => mb_substr($text, 0, self::TEXT),
        ], 'what_they_do');
        $brand = $out['brand_name'] ?? null;

        return [
            'what_they_do' => trim((string) ($out['what_they_do'] ?? '')),
            'facts' => self::strings($out['facts'] ?? []),
            'enough' => (bool) ($out['enough'] ?? false),
            'brand_name' => is_string($brand) ? trim($brand) : '',
            'model' => (string) ($out['model'] ?? ''),
        ];
    }

    /**
     * $city stays in the node's API for compatibility; the pipeline sends null and the node ignores it.
     *
     * @param  array<string, mixed>  $facts  the stored Company::$facts
     * @return array{ok: bool, sentence: string, problems: array<int, string>}
     */
    public function hook(string $company, string $language, array $facts, ?string $city): array
    {
        $city = trim((string) $city);
        $out = $this->post('/outreach/hook', [
            'company' => self::company($company),
            'language' => $language,
            'what_they_do' => mb_substr(trim((string) ($facts['what_they_do'] ?? '')), 0, self::WHAT_THEY_DO),
            'facts' => array_map(
                static fn (string $fact): string => mb_substr($fact, 0, self::FACT),
                array_slice(self::strings($facts['facts'] ?? []), 0, self::FACTS),
            ),
            'city' => $city !== '' ? mb_substr($city, 0, self::CITY) : null,
        ], 'ok');

        return [
            'ok' => (bool) ($out['ok'] ?? false),
            'sentence' => trim((string) ($out['sentence'] ?? '')),
            'problems' => self::strings($out['problems'] ?? []),
        ];
    }

    /**
     * Whether the node is up: GET /health answers status ok, its Ollama is reachable and the model is pulled
     * (llm.ready; a missing or renamed model fails every request while /health still answers). Used to tell an outage
     * from one lead's failed request (NodeOutageCheck). Short connect timeout; the node's /health itself asks
     * Ollama twice (up to about 18 s), hence the total. A healthy answer is recorded; a failure is left to the
     * error the failed request already recorded.
     */
    public function healthy(): bool
    {
        try {
            $response = Http::connectTimeout(self::HEALTH_CONNECT)->timeout(self::HEALTH_TIMEOUT)->acceptJson()
                ->get(rtrim((string) config('outreach.pipeline.ai_node_url'), '/').'/health');
        } catch (ConnectionException) {
            return false;
        }
        $json = $response->json();
        $llm = is_array($json['llm'] ?? null) ? $json['llm'] : [];
        $healthy = $response->successful() && is_array($json) && ($json['status'] ?? null) === 'ok'
            && ($llm['llm'] ?? true) !== false && ($llm['ready'] ?? true) !== false;
        if ($healthy) {
            $this->recordOk();
        }

        return $healthy;
    }

    /** The node needs 1..200 characters; an empty name is this company's problem, not the node's. */
    private static function company(string $company): string
    {
        $company = trim($company);
        if ($company === '') {
            throw new AiNodeRejected('empty company name');
        }

        return mb_substr($company, 0, self::COMPANY);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  string  $contractKey  a key every answer of this endpoint has
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload, string $contractKey): array
    {
        $url = rtrim((string) config('outreach.pipeline.ai_node_url'), '/').$path;
        $token = (string) config('outreach.pipeline.ai_node_token', '');

        try {
            $response = Http::connectTimeout(10)
                ->timeout((int) config('outreach.pipeline.timeout', 120))
                ->withHeaders($token !== '' ? ['X-AI-Token' => $token] : [])
                ->acceptJson()
                ->post($url, $payload);
        } catch (ConnectionException|RequestException $e) {
            $error = ($e instanceof ConnectionException ? 'connection: ' : 'request: ').$e->getMessage();
            $this->recordDown($error);
            throw new AiNodeUnavailable($error, previous: $e);
        }

        if ($response->status() === 422) {
            $this->recordOk();
            throw new AiNodeRejected("HTTP 422 from {$path}: ".mb_substr($response->body(), 0, 300));
        }
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            $error = "HTTP {$response->status()} from {$path}";
            $this->recordDown($error);
            throw new AiNodeUnavailable($error);
        }
        if (! array_key_exists($contractKey, $json)) {
            $error = "unexpected response from {$path}";
            $this->recordDown($error);
            throw new AiNodeUnavailable($error);
        }
        $this->recordOk();

        return $json;
    }

    /** Health is a side record: failing to write it must not mask the node's real outcome. */
    private function recordOk(): void
    {
        try {
            $this->health->recordOk(Carbon::now());
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function recordDown(string $error): void
    {
        try {
            $this->health->recordDown($error, Carbon::now());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array<int, string> non-empty trimmed strings */
    private static function strings(mixed $value): array
    {
        return array_values(array_filter(
            array_map(static fn ($v): string => is_string($v) ? trim($v) : '', is_array($value) ? $value : []),
            static fn (string $v): bool => $v !== '',
        ));
    }
}
