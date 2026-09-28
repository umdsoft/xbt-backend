<?php

declare(strict_types=1);

namespace App\Domains\It\Services;

use App\Domains\It\Jobs\ForwardLeadToCrm;
use App\Domains\It\Models\Lead;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\Locale;

/**
 * Stores a validated contact-form lead and, when IT_FORWARD_LEADS_TO_CRM is
 * on, queues it for the Outreach CRM. The lead row is the source of truth: a
 * CRM failure never touches it beyond the crm_* diagnostic columns.
 */
final class LeadService
{
    /** @param  array<string, mixed>  $data  validated StoreLeadRequest data */
    public function store(array $data, ?string $ip): Lead
    {
        $lead = Lead::query()->create([
            'company' => trim((string) $data['company']),
            'country' => strtoupper((string) $data['country']),
            'sector' => $data['sector'],
            'team_size' => $data['team_size'],
            'interest' => $data['interest'],
            'name' => trim((string) $data['name']),
            'email' => strtolower(trim((string) $data['email'])),
            'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
            'call_request' => $data['call_request'] ?? null,
            'message' => isset($data['message']) && trim((string) $data['message']) !== '' ? (string) $data['message'] : null,
            'locale' => Locale::resolve($data['locale'] ?? null),
            'consent_at' => now(),
            'ip_hash' => IpHasher::hash($ip),
            'status' => Lead::STATUS_NEW,
        ]);

        if ((bool) config('it.crm.forward_leads')) {
            ForwardLeadToCrm::dispatch($lead->id)->afterCommit();
        }

        return $lead;
    }
}
