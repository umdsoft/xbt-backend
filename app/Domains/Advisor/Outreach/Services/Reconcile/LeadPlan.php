<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Reconcile;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use Illuminate\Support\Carbon;

/**
 * What outreach:reconcile-undelivered does to one lead (LeadPlanner). Read-only; UndeliveredReconciler applies it.
 *
 * Actions (the command's counts): undelivered | superseded | no_portal_link (a letter cancelled with that reason),
 * follow_up_draft, reset_verified | reset_verified_person_drafts (the lead holds other letters, so the pipeline will
 * not draft it: a person does), no_draft:<why>, stage_kept:<why>.
 */
final class LeadPlan
{
    public const UNDELIVERED = 'undelivered';

    public const SUPERSEDED = 'superseded';

    public const NO_PORTAL_LINK = 'no_portal_link';

    public const FOLLOW_UP_DRAFT = 'follow_up_draft';

    public const RESET = 'reset_verified';

    public const RESET_PERSON_DRAFTS = 'reset_verified_person_drafts';

    /**
     * @param  list<array{message: Message, contact: Contact, reason: string, action: string}>  $cancels
     * @param  list<array{contact: Contact, previous: Message, letter: array{subject: string, body: string}, scheduled_for: ?Carbon}>  $drafts
     * @param  list<array{contact: ?Contact, step: ?int, action: string}>  $notes  decisions that change nothing
     * @param  ?string  $reset  RESET | RESET_PERSON_DRAFTS, or null to keep the stage
     */
    public function __construct(
        public readonly Company $company,
        public readonly array $cancels = [],
        public readonly array $drafts = [],
        public readonly array $notes = [],
        public readonly ?string $reset = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->cancels === [] && $this->drafts === [] && $this->notes === [] && $this->reset === null;
    }
}
