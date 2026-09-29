<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Client of the AI-node's outreach endpoints (ai-node outreach/router.py).
 * Any failure to get a usable answer throws AiNodeUnavailable: the pipeline
 * then stops the run without changing anything and tries again later.
 */
final class AiNodeClient
{
    public function __construct(private readonly PipelineHealth $health) {}

    /** @return array{what_they_do: string, facts: array<int, string>, enough: bool, model: string} */
    public function facts(string $company, string $domain, string $text): array
    {
        $out = $this->post('/outreach/facts', ['company' => $company, 'domain' => $domain, 'text' => $text]);

        return [
            'what_they_do' => trim((string) ($out['what_they_do'] ?? '')),
            'facts' => self::strings($out['facts'] ?? []),
            'enough' => (bool) ($out['enough'] ?? false),
            'model' => (string) ($out['model'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $facts  the stored Company::$facts
     * @return array{ok: bool, sentence: string, problems: array<int, string>}
     */
    public function hook(string $company, string $language, array $facts, ?string $city): array
    {
        $out = $this->post('/outreach/hook', [
            'company' => $company,
            'language' => $language,
            'what_they_do' => (string) ($facts['what_they_do'] ?? ''),
            'facts' => array_slice(self::strings($facts['facts'] ?? []), 0, 3),
            'city' => $city !== null && $city !== '' ? $city : null,
        ]);

        return [
            'ok' => (bool) ($out['ok'] ?? false),
            'sentence' => trim((string) ($out['sentence'] ?? '')),
            'problems' => self::strings($out['problems'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        $url = rtrim((string) config('outreach.pipeline.ai_node_url'), '/').$path;
        $token = (string) config('outreach.pipeline.ai_node_token', '');

        try {
            $response = Http::connectTimeout(10)
                ->timeout((int) config('outreach.pipeline.timeout', 120))
                ->withHeaders($token !== '' ? ['X-AI-Token' => $token] : [])
                ->acceptJson()
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            $this->health->recordDown('connection: '.$e->getMessage(), Carbon::now());
            throw new AiNodeUnavailable('connection: '.$e->getMessage(), previous: $e);
        }

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            $error = "HTTP {$response->status()} from {$path}";
            $this->health->recordDown($error, Carbon::now());
            throw new AiNodeUnavailable($error);
        }
        $this->health->recordOk(Carbon::now());

        return $json;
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
