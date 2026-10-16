<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Support;

use App\Domains\Advisor\Outreach\Models\Message;
use Illuminate\Database\Eloquent\Builder;

/**
 * Letters outreach:reconcile-undelivered took back (2026-10-09): cancelled, their reason in `last_error`. None of them
 * reached anyone: like every cancelled letter they do not count as written to (PipelineQueries::unwrittenContacts), so
 * the pipeline drafts such a lead afresh. Not part of UndeliverableLetters' «set aside» reasons on purpose.
 *
 *   undelivered:mail_server_offline  marked sent, but the mail server never delivered it (kept its sent_at)
 *   superseded:reconcile             not sent yet; replaced by a new draft or no longer due
 *   superseded:no_portal_link        approved but without the investment portal link (owner decision 2026-10-09)
 */
final class TakenBack
{
    public const UNDELIVERED = 'undelivered:mail_server_offline';

    public const SUPERSEDED = 'superseded:reconcile';

    public const NO_PORTAL_LINK = 'superseded:no_portal_link';

    public const REASONS = [self::UNDELIVERED, self::SUPERSEDED, self::NO_PORTAL_LINK];

    /**
     * Narrows a messages query to the letters that were NOT taken back.
     *
     * @param  Builder<Message>  $messages
     * @return Builder<Message>
     */
    public static function except(Builder $messages): Builder
    {
        return $messages->where(fn (Builder $q) => $q->where('status', '!=', Message::CANCELLED)
            ->orWhereNull('last_error')
            ->orWhereNotIn('last_error', self::REASONS));
    }
}
