<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use RuntimeException;
use Throwable;

/**
 * The AI-node (or its Ollama) did not answer usefully. NodeOutageCheck decides whether the node is down (stop this
 * run, touch no lead, retry on the next one) or only this lead's request failed.
 */
final class AiNodeUnavailable extends RuntimeException
{
    /** @param  bool  $systemic  the node is known to be broken (e.g. RejectionStreak): stop at once, never one lead's */
    public function __construct(string $message = '', public readonly bool $systemic = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
