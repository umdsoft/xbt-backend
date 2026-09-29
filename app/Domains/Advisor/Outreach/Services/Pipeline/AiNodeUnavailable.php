<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use RuntimeException;

/** The AI-node (or its Ollama) did not answer usefully: stop this run, retry on the next one. */
final class AiNodeUnavailable extends RuntimeException {}
