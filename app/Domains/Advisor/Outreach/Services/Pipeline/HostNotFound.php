<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

/**
 * A host of the site does not resolve. read() keeps treating it as SiteUnreachable (the pipeline counts dead
 * domains); contactPages() reports PageStatus::NoDns when neither the domain nor its www host resolves.
 */
final class HostNotFound extends SiteUnreachable {}
