<?php

declare(strict_types=1);

namespace App\Domains\It\Jobs;

use App\Domains\It\Services\Crm\CrmForwardBusy;
use App\Domains\It\Services\Crm\LeadCrmForwarder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queue wrapper around LeadCrmForwarder. Guarded by IT_FORWARD_LEADS_TO_CRM:
 * with the flag off it does nothing. Transient failures are retried with
 * backoff; business-rule rejections are recorded on the lead and not retried.
 * The lead itself is never modified beyond its crm_* columns.
 */
final class ForwardLeadToCrm implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800, 3600];

    public function __construct(public readonly string $leadId) {}

    public function handle(LeadCrmForwarder $forwarder): void
    {
        if (! (bool) config('it.crm.forward_leads')) {
            return;
        }

        try {
            $result = $forwarder->forward($this->leadId);
        } catch (CrmForwardBusy) {
            $this->release(30);

            return;
        }

        if (! $result->isForwarded()) {
            Log::info('it: lead not forwarded to CRM', [
                'lead_id' => $this->leadId,
                'outcome' => $result->outcome,
                'reason' => $result->reason,
            ]);
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::error('it: forwarding lead to CRM failed permanently', [
            'lead_id' => $this->leadId,
            'error' => $e?->getMessage(),
        ]);
    }
}
