<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\ReplyLetters;

use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «AI билан жавоб тайёрлаш» (owner request 2026-10-13): a person asks for reply-letter drafts; Claude Code on the
 * owner's office PC (his subscription, no server LLM) polls for the request every 5 minutes with its MCP token,
 * takes it, drafts one reply letter per reply that needs an answer (draft_reply_letter) and finishes it
 * (finish_reply_draft_request). Drafts only: every answer still waits for a person's approval in «Жавоблар».
 *
 * One request at a time, stored in outreach_send_state (row lock, so a take is atomic):
 *   pending  asked, not taken yet          picked  the PC took it, Claude is writing
 *   done     finished, with its counts     stale   picked more than STALE_MINUTES ago and never finished
 * A click while pending or picked starts nothing and returns the open request; done or stale opens a new one.
 *
 * Scope (owner request 2026-10-17, «AI билан ёзиш» on one reply): `reply_ids` null = every reply that needs an answer,
 * else only these. Nothing asked is ever lost:
 *   - while a request is pending, a new ask merges into it (all wins over a list; lists are joined);
 *   - while one is picked, an ask its scope does not already name waits in `queued` (merged the same way), and the
 *     queued request becomes the pending one as soon as the picked one is done or stale.
 */
final class ReplyDraftRequest
{
    public const KEY = 'reply_draft_request';

    public const PENDING = 'pending';

    public const PICKED = 'picked';

    public const DONE = 'done';

    public const STALE = 'stale';

    public const STALE_MINUTES = 30;

    public const NOTE_MAX = 1000;

    public function __construct(
        private readonly OutreachGate $gate,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Opens a request, or returns the open one (pressing twice starts nothing twice).
     *
     * @return array{request: array<string, mixed>, created: bool}
     */
    public function ask(Actor $actor, Carbon $now, ?string $replyId = null): array
    {
        $this->requireApprover($actor);
        $scope = $replyId === null ? null : [$replyId];

        return $this->locked(function (?array $stored) use ($actor, $now, $scope, $replyId): array {
            $current = self::view($stored, $now);
            $audit = ['reply_id' => $replyId];

            if ($current !== null && $current['status'] === self::PENDING) {
                $merged = self::merge($current['reply_ids'] ?? null, $scope);
                if ($merged !== ($current['reply_ids'] ?? null) || ($stored['id'] ?? null) !== $current['id']) {
                    $current['reply_ids'] = $merged;
                    $this->store($current, $now);   // also makes a promoted queued request the stored one
                    $this->audit->log($actor, 'reply_drafts.requested', 'reply_draft_request', (string) $current['id'], $audit + ['merged' => true]);
                }

                return ['request' => $current, 'created' => false];
            }

            if ($current !== null && $current['status'] === self::PICKED) {
                if (! self::covers($current['reply_ids'] ?? null, $scope, strict: true)) {
                    $queued = $current['queued'] ?? null;
                    $current['queued'] = $queued === null
                        ? self::fresh($actor, $now, $scope)
                        : ['reply_ids' => self::merge($queued['reply_ids'] ?? null, $scope)] + $queued;
                    $this->store($current, $now);
                    $this->audit->log($actor, 'reply_drafts.requested', 'reply_draft_request', (string) $current['queued']['id'], $audit + ['queued' => true]);
                }

                return ['request' => $current, 'created' => false];
            }

            $request = self::fresh($actor, $now, $scope) + ['status' => self::PENDING, 'picked_at' => null, 'finished_at' => null,
                'drafted' => null, 'skipped' => null, 'note' => null, 'queued' => null];
            $this->store($request, $now);
            $this->audit->log($actor, 'reply_drafts.requested', 'reply_draft_request', $request['id'], $audit);

            return ['request' => $request, 'created' => true];
        });
    }

    /**
     * Where one reply stands: pending (asked, waiting for the PC), picked (Claude is writing it) or null.
     */
    public function replyStatus(string $replyId, Carbon $now): ?string
    {
        $current = $this->current($now);
        $scope = [$replyId];

        return match (true) {
            $current === null => null,
            in_array($current['status'], [self::PENDING, self::PICKED], true) && self::covers($current['reply_ids'] ?? null, $scope) => $current['status'],
            isset($current['queued']) && self::covers($current['queued']['reply_ids'] ?? null, $scope) => self::PENDING,
            default => null,
        };
    }

    /** @return array{id: string, reply_ids: ?array<int, string>, requested_at: string, requested_by: ?string} */
    private static function fresh(Actor $actor, Carbon $now, ?array $scope): array
    {
        return ['id' => (string) Str::uuid(), 'reply_ids' => $scope, 'requested_at' => $now->toIso8601String(), 'requested_by' => $actor->userId()];
    }

    /**
     * @param  array<int, string>|null  $a  null = every reply
     * @param  array<int, string>|null  $b
     * @return array<int, string>|null
     */
    private static function merge(?array $a, ?array $b): ?array
    {
        return $a === null || $b === null ? null : array_values(array_unique([...$a, ...$b]));
    }

    /**
     * Whether scope $have takes in $want. $strict: a request already being written takes in only replies it names —
     * an "all" run may have listed its replies before $want needed an answer, so $want waits in the queue.
     *
     * @param  array<int, string>|null  $have
     * @param  array<int, string>|null  $want
     */
    private static function covers(?array $have, ?array $want, bool $strict = false): bool
    {
        if ($have === null) {
            // Pressing «AI билан жавоб тайёрлаш» again while an all-request is written starts nothing; one reply waits.
            return $want === null || ! $strict;
        }

        return $want !== null && array_diff($want, $have) === [];
    }

    /** @return array<string, mixed>|null the latest request as the UI sees it (stale computed) */
    public function current(Carbon $now): ?array
    {
        return self::view($this->read(), $now);
    }

    /**
     * The PC takes the pending request (atomically). Null when nothing is pending: another run took it, or none.
     *
     * @return array<string, mixed>|null
     */
    public function take(Actor $actor, Carbon $now): ?array
    {
        $this->gate->require($actor, OutreachGate::APPROVE);

        return $this->locked(function (?array $stored) use ($actor, $now): ?array {
            $current = self::view($stored, $now);
            if ($current === null || $current['status'] !== self::PENDING) {
                return null;
            }

            $current = ['status' => self::PICKED, 'picked_at' => $now->toIso8601String(), 'picked_by_token' => $actor->mcpTokenId] + $current;
            $this->store($current, $now);
            $this->audit->log($actor, 'reply_drafts.picked', 'reply_draft_request', (string) $current['id']);

            return $current;
        });
    }

    /** @return array<string, mixed> the finished request */
    public function finish(Actor $actor, string $id, int $drafted, int $skipped, ?string $note, Carbon $now): array
    {
        $this->gate->require($actor, OutreachGate::APPROVE);

        return $this->locked(function (?array $stored) use ($actor, $id, $drafted, $skipped, $note, $now): array {
            // The request Claude worked on, even when it turned stale and a queued one is pending behind it.
            $current = self::view($stored, $now, promote: false);
            if ($current === null || $current['id'] !== $id) {
                throw new RuleViolation(RuleViolation::NOT_FOUND, 'Бундай сўров йўқ.');
            }
            if ($current['status'] === self::DONE) {
                throw new RuleViolation(RuleViolation::IRREVERSIBLE, 'Сўров аллақачон якунланган.', ['status' => $current['status']]);
            }

            $note = $note === null ? null : mb_substr(trim($note), 0, self::NOTE_MAX);
            $current = [
                'status' => self::DONE,
                'finished_at' => $now->toIso8601String(),
                'drafted' => max(0, $drafted),
                'skipped' => max(0, $skipped),
                'note' => $note === '' ? null : $note,
            ] + $current;
            $this->store($current, $now);
            $this->audit->log($actor, 'reply_drafts.finished', 'reply_draft_request', $id, [
                'drafted' => $current['drafted'], 'skipped' => $current['skipped'], 'note' => $current['note'],
            ]);

            return $current;
        });
    }

    /**
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>|null
     */
    private static function view(?array $stored, Carbon $now, bool $promote = true): ?array
    {
        if ($stored === null || ! isset($stored['id'], $stored['status'])) {
            return null;
        }
        $stale = $stored['status'] === self::PICKED && $stored['picked_at'] !== null
            && Carbon::parse((string) $stored['picked_at'])->addMinutes(self::STALE_MINUTES)->lessThan($now);
        $view = ($stale ? ['status' => self::STALE] + $stored : $stored) + ['reply_ids' => null, 'queued' => null];

        // A request queued behind a finished (or abandoned) one is the pending one now.
        if ($promote && in_array($view['status'], [self::DONE, self::STALE], true) && is_array($view['queued'])) {
            return $view['queued'] + ['status' => self::PENDING, 'picked_at' => null, 'finished_at' => null,
                'drafted' => null, 'skipped' => null, 'note' => null, 'queued' => null, 'reply_ids' => null];
        }

        return $view;
    }

    private function requireApprover(Actor $actor): void
    {
        $this->gate->require($actor, OutreachGate::APPROVE);
    }

    /**
     * Runs $fn with the request row locked (created empty first, so even the first request is serialized).
     *
     * @template T
     *
     * @param  callable(array<string, mixed>|null): T  $fn
     * @return T
     */
    private function locked(callable $fn): mixed
    {
        $db = DB::connection('advisor');

        return $db->transaction(function () use ($db, $fn) {
            $db->table('outreach_send_state')->insertOrIgnore(['key' => self::KEY, 'value' => null, 'updated_at' => now()->toIso8601String()]);
            $raw = $db->table('outreach_send_state')->where('key', self::KEY)->lockForUpdate()->value('value');

            return $fn(self::decode($raw));
        });
    }

    /** @return array<string, mixed>|null */
    private function read(): ?array
    {
        return self::decode(DB::connection('advisor')->table('outreach_send_state')->where('key', self::KEY)->value('value'));
    }

    /** @return array<string, mixed>|null */
    private static function decode(mixed $raw): ?array
    {
        $value = $raw === null ? null : json_decode((string) $raw, true);

        return is_array($value) && $value !== [] ? $value : null;
    }

    /** @param  array<string, mixed>  $request */
    private function store(array $request, Carbon $now): void
    {
        DB::connection('advisor')->table('outreach_send_state')->where('key', self::KEY)
            ->update(['value' => json_encode($request), 'updated_at' => $now->toIso8601String()]);
    }
}
