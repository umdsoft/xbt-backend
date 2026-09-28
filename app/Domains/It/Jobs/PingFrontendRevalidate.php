<?php

declare(strict_types=1);

namespace App\Domains\It\Jobs;

use App\Domains\It\Services\FrontendRevalidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * POST {IT_NUXT_REVALIDATE_URL} with `X-Revalidate-Secret` and
 * `{tags: [...]}` or `{all: true}`. Nuxt answers 204.
 */
final class PingFrontendRevalidate implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function handle(FrontendRevalidator $revalidator): void
    {
        $url = (string) config('it.revalidate.url');
        if ($url === '') {
            return;
        }

        $tags = $revalidator->takePending();
        if ($tags === []) {
            return;
        }

        $body = in_array('*', $tags, true) || count($tags) > FrontendRevalidator::MAX_TAGS
            ? ['all' => true]
            : ['tags' => $tags];

        try {
            $response = Http::timeout((int) config('it.revalidate.timeout', 5))
                ->acceptJson()
                ->withHeaders(['X-Revalidate-Secret' => (string) config('it.revalidate.secret')])
                ->post($url, $body);
        } catch (\Throwable $e) {
            $revalidator->restore($tags);
            throw $e;
        }

        if ($response->failed()) {
            $revalidator->restore($tags);
            Log::warning('it: frontend revalidation failed', ['status' => $response->status()]);

            throw new RuntimeException('Frontend revalidation answered HTTP '.$response->status());
        }
    }
}
