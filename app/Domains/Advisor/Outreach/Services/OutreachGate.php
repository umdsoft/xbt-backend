<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Support\AdvisorAccess;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Who may see and change which lead (PLAN-crm.md §4).
 *
 * viloyat: every lead (permission `outreach.all`, covered by `*`).
 * tuman:   changes only leads it owns; other advisors' leads answer 404, not
 *          403. With `outreach.observe` (owner decision 2026-09-29) it may also
 *          look at every lead card and the statistics, and with
 *          `outreach.observe_threads` (owner decision 2026-10-13, revocable on
 *          its own) read every lead's replies and conversation thread — our
 *          letters, their replies, reply-letter drafts and answers — read-only:
 *          classifying, marking handled, drafting, editing, approving and
 *          sending stay with the lead's owner (and approving with
 *          `outreach.approve`). Mail matched to no lead stays viloyat-only.
 * operator district (config outreach.operator_districts, 2026-10-13): its tuman
 *          advisor gets the viloyat's outreach rights (`outreach.all`,
 *          `outreach.approve`) through AdvisorAccess, but not `outreach.send_admin`
 *          (sending controls) nor `outreach.mcp`.
 * system:  unrestricted (internal jobs, no user).
 */
final class OutreachGate
{
    public const VIEW = 'outreach.view';

    public const MANAGE = 'outreach.manage';

    public const APPROVE = 'outreach.approve';

    public const MCP = 'outreach.mcp';

    public const ALL_LEADS = 'outreach.all';

    public const OBSERVE = 'outreach.observe';

    /** Read every lead's replies and thread (never change them). */
    public const OBSERVE_THREADS = 'outreach.observe_threads';

    /** Sending controls: pause, breaker, mailboxes, queue fixes (SendingAdmin). Viloyat only (`*`). */
    public const SEND_ADMIN = 'outreach.send_admin';

    public function __construct(private readonly AdvisorAccess $access) {}

    public function can(User $user, string $permission): bool
    {
        return $this->access->can($user, $permission);
    }

    public function seesAll(?User $user): bool
    {
        return $user === null || $this->access->can($user, self::ALL_LEADS);
    }

    public function actorSeesAll(Actor $actor): bool
    {
        return $actor->user === null || $this->seesAll($actor->user);
    }

    public function require(Actor $actor, string $permission): void
    {
        if ($actor->user !== null && ! $this->access->can($actor->user, $permission)) {
            throw new RuleViolation(RuleViolation::FORBIDDEN, 'Бу амал учун ҳуқуқ йўқ.');
        }
    }

    public function canAccess(Actor $actor, Company $company): bool
    {
        return $this->actorSeesAll($actor) || $company->owner_user_id === $actor->userId();
    }

    /**
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function scope(Builder $query, Actor $actor): Builder
    {
        return $this->actorSeesAll($actor)
            ? $query
            : $query->where('owner_user_id', $actor->userId());
    }

    /** May look at every lead card and the statistics (not letters or replies). */
    public function observesAll(Actor $actor): bool
    {
        return $this->actorSeesAll($actor) || ($actor->user !== null && $this->access->can($actor->user, self::OBSERVE));
    }

    /**
     * Leads the actor may look at: scope() plus, for observers, everyone's.
     * Only for read-only lists, cards and statistics.
     *
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function observeScope(Builder $query, Actor $actor): Builder
    {
        return $this->observesAll($actor) ? $query : $this->scope($query, $actor);
    }

    /** May read every lead's replies and conversation thread (read-only). */
    public function observesThreads(Actor $actor): bool
    {
        return $this->actorSeesAll($actor) || ($actor->user !== null && $this->access->can($actor->user, self::OBSERVE_THREADS));
    }

    /** A lead whose thread the actor may read, or not_found; canAccess() says whether it may act on it. */
    public function threadCompany(Actor $actor, string $id): Company
    {
        $query = $this->observesThreads($actor) ? Company::query() : $this->scope(Company::query(), $actor);
        $company = Str::isUuid($id) ? $query->whereKey($id)->first() : null;

        return $company ?? throw new RuleViolation(RuleViolation::NOT_FOUND, 'Лид топилмади.');
    }

    /** A lead card the actor may look at, or not_found; canAccess() says whether it may change it. */
    public function observedCompany(Actor $actor, string $id): Company
    {
        $company = Str::isUuid($id) ? $this->observeScope(Company::query(), $actor)->whereKey($id)->first() : null;

        if ($company === null) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Лид топилмади.');
        }

        return $company;
    }

    /** Load a lead the actor may access, or fail with not_found. */
    public function company(Actor $actor, string $id, bool $lock = false): Company
    {
        $query = $this->scope(Company::query(), $actor)->whereKey($id);
        $company = Str::isUuid($id) ? ($lock ? $query->lockForUpdate() : $query)->first() : null;

        if ($company === null) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Лид топилмади.');
        }

        return $company;
    }
}
