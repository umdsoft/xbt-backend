<?php

declare(strict_types=1);

namespace App\Domains\It\Http;

use App\Domains\It\Support\ContentVersion;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Cached, conditional JSON for the public API.
 *
 * The payload is built once per (content version, endpoint, locale, params)
 * and kept for `it.public.cache_ttl`; any CMS write bumps the version.
 * Responses carry `Cache-Control: public, max-age=60` and a strong ETag, and
 * answer `304` to a matching `If-None-Match`.
 */
final class PublicResponder
{
    public function __construct(private readonly ContentVersion $version) {}

    /**
     * @param  array<string, mixed>  $params  everything the payload depends on
     * @param  Closure(): mixed  $build  returns the payload, or null for 404
     */
    public function respond(Request $request, string $endpoint, array $params, Closure $build): JsonResponse
    {
        ksort($params);
        $key = sprintf(
            'it:public:%s:%s:%s',
            $this->version->current(),
            $endpoint,
            md5((string) json_encode($params)),
        );

        /** @var array{found: bool, json: string} $entry */
        $entry = Cache::remember($key, (int) config('it.public.cache_ttl', 3600), static function () use ($build): array {
            $payload = $build();

            return $payload === null
                ? ['found' => false, 'json' => '']
                : ['found' => true, 'json' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        });

        if (! $entry['found']) {
            return new JsonResponse(['message' => 'Not found.'], 404);
        }

        $response = new JsonResponse($entry['json'], 200, [], 0, true);
        $response->setEtag(md5($entry['json']));
        $response->setPublic();
        $response->setMaxAge((int) config('it.public.max_age', 60));
        $response->isNotModified($request);

        return $response;
    }
}
