<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use RuntimeException;

/** The AI-node refused this one request (e.g. 422 validation): skip this company, the node itself is fine. */
final class AiNodeRejected extends RuntimeException {}
