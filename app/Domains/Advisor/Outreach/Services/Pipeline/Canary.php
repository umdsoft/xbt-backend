<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Whether the server reaches websites at all: the canary site (config outreach.pipeline.canary_domain) read through
 * the same reader and rules. Asked when several company sites in a row were unreachable (FactsStep, ContactsTidy):
 * if it answers, those sites are the leads' own problem; if not, the cause is ours and no lead is touched.
 */
final class Canary
{
    public function __construct(private readonly WebsiteReader $reader) {}

    /**
     * Only a read that returns page text counts (any length: example.com's page is shorter than a company page must
     * be). A network failure, a content refusal (4xx, not HTML, no text, an SSRF rule) or a malformed setting that
     * makes no request is not answering.
     */
    public function answers(): bool
    {
        $domain = strtolower(trim((string) config('outreach.pipeline.canary_domain')));
        if (! WebsiteReader::isDomain($domain)) {
            Log::warning('outreach.pipeline.canary_invalid', ['canary_domain' => $domain]);

            return false;
        }
        try {
            return $this->reader->read($domain, minText: 1) !== null;
        } catch (SiteUnreachable) {
            return false;
        } catch (Throwable $e) {
            report($e);

            return false; // unknown: treat it as a common cause and touch no lead
        }
    }
}
