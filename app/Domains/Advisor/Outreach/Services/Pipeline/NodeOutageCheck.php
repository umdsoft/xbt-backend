<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

/**
 * What an AiNodeUnavailable on one lead means (final-fix brief 2, B). The node runs on the owner's PC and is often
 * off; that must not mark or reorder leads. So the node's /health decides: down → an outage, the run stops and no
 * lead is touched; up → this lead's request failed (e.g. a timeout on its input), the lead records it and the run
 * goes on. Only one such lead failure per pipeline run: a second one stops the run without touching that lead.
 * One instance per run, shared by the facts and draft steps.
 */
final class NodeOutageCheck
{
    private bool $leadFailureSeen = false;

    public function __construct(private readonly AiNodeClient $node) {}

    /** @return bool true = the failure is this lead's (record it, go on); false = an outage (touch nothing, stop) */
    public function isLeadFailure(AiNodeUnavailable $e): bool
    {
        if ($e->systemic || $this->leadFailureSeen || ! $this->node->healthy()) {
            return false;
        }

        return $this->leadFailureSeen = true;
    }
}
