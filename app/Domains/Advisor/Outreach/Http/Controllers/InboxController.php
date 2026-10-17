<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Http\InboxPresenter;
use App\Domains\Advisor\Outreach\Http\OutreachPresenter;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\ReplyLetters\ReplyLetterRules;
use App\Domains\Advisor\Outreach\Services\ReplyLetters\ReplyLetterService;
use App\Domains\Advisor\Outreach\Services\ReplyService;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Incoming mail inbox and conversation thread for the advisor UI. Reply text
 * is returned under untrusted_* keys and must be rendered escaped.
 */
class InboxController extends OutreachController
{
    /** `answer` filter of the inbox: reply letter states (InboxPresenter::answer). */
    private const ANSWER_FILTERS = ['needed', 'draft', 'queued', 'sent'];

    public function __construct(
        OutreachGate $gate,
        OutreachPresenter $present,
        private readonly ReplyService $replies,
        private readonly InboxPresenter $inbox,
        private readonly ReplyLetterService $letters,
    ) {
        parent::__construct($gate, $present);
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::VIEW);
        $f = $request->validate([
            'unclassified' => ['nullable', 'boolean'],
            'needs_attention' => ['nullable', 'boolean'],
            'kind' => ['nullable', Rule::in(Reply::KINDS)],
            'box' => ['nullable', Rule::in(Reply::BOXES)],
            'classification' => ['nullable', Rule::in(Reply::CLASSIFICATIONS)],
            'company_id' => ['nullable', 'uuid'],
            'answer' => ['nullable', Rule::in(self::ANSWER_FILTERS)],
            'since' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->replies->scope($actor)
            ->when($request->boolean('unclassified'), fn (Builder $q) => $q->whereNull('classification'))
            // «Эътибор талаб»: only what this advisor may act on (observers read others' replies, never act on them).
            ->when($request->boolean('needs_attention'), fn (Builder $q) => $q->where('classification', 'interested')->whereNull('handled_at')
                ->whereIn('id', $this->replies->writeScope($actor)->select('id')))
            ->when($f['kind'] ?? null, fn (Builder $q, string $v) => $q->where('kind', $v))
            ->when($f['box'] ?? null, fn (Builder $q, string $v) => $q->whereRaw('('.Reply::BOX_SQL.') = ?', [$v]))
            ->when($f['classification'] ?? null, fn (Builder $q, string $v) => $q->where('classification', $v))
            ->when($f['company_id'] ?? null, fn (Builder $q, string $v) => $q->where('company_id', $v))
            ->when($f['since'] ?? null, fn (Builder $q, string $v) => $q->where('received_at', '>=', $v))
            ->when($f['answer'] ?? null, fn (Builder $q, string $v) => $this->answerFilter($q, $v))
            ->orderByDesc('received_at')
            ->paginate($this->perPage($request));

        return response()->json([
            'data' => $this->inbox->replies($page->getCollection(), null, $actor),
            'meta' => $this->meta($page) + ['boxes' => $this->boxCounts($actor, $f['company_id'] ?? null)],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::VIEW);

        return response()->json(['reply' => $this->inbox->replies(collect([$this->replies->find($actor, $id)]), null, $actor)[0]]);
    }

    public function classify(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(ReplyService::classifyRules());
        $actor = $this->actor($request);
        $result = $this->replies->classify($actor, $id, $data['classification'], $data['summary'] ?? null);

        return response()->json([
            'reply' => $this->inbox->replies(collect([$result['reply']]), null, $actor)[0],
            'changed' => $result['changed'],
            'effects' => $result['effects'],
        ]);
    }

    public function handled(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $reply = $this->replies->markHandled($actor, $id);

        return response()->json(['reply' => $this->inbox->replies(collect([$reply]), null, $actor)[0]]);
    }

    /** Approve the reply letter (with the person's edits) and send it now — `outreach.approve`, UI only. */
    public function approveAnswer(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(ReplyLetterService::approveRules());
        $actor = $this->actor($request);
        $result = $this->letters->approveAndSend($actor, $id, $data['subject'], $data['body'], $data['body_hash']);

        return response()->json([
            'reply' => $this->inbox->replies(collect([$this->replies->find($actor, $id)]), null, $actor)[0],
            'outcome' => $result['outcome'],
        ]);
    }

    /** Write the answer by hand (create or replace the draft as the person's); with send=true approve and send it now. */
    public function writeAnswer(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(ReplyLetterService::writeRules());
        $actor = $this->actor($request);
        $result = $this->letters->write($actor, $id, $data['subject'] ?? null, $data['body'], (bool) ($data['send'] ?? false));

        return response()->json([
            'reply' => $this->inbox->replies(collect([$this->replies->find($actor, $id)]), null, $actor)[0],
            'outcome' => $result['outcome'],
        ]);
    }

    /** Drop the reply letter draft (or an approved answer still waiting). */
    public function cancelAnswer(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $this->letters->cancel($actor, $id);

        return response()->json(['reply' => $this->inbox->replies(collect([$this->replies->find($actor, $id)]), null, $actor)[0]]);
    }

    /** @param  Builder<Reply>  $q */
    /** Tab badges: how many rows of the actor's scope fall in each inbox box. */
    private function boxCounts(Actor $actor, ?string $companyId): array
    {
        $counts = $this->replies->scope($actor)
            ->when($companyId, fn (Builder $q, string $v) => $q->where('company_id', $v))
            ->reorder()
            ->selectRaw(Reply::BOX_SQL.' AS box, COUNT(*) AS n')
            ->groupByRaw(Reply::BOX_SQL)
            ->pluck('n', 'box');

        return collect(Reply::BOXES)->mapWithKeys(fn (string $b) => [$b => (int) ($counts[$b] ?? 0)])->all();
    }

    private function answerFilter(Builder $q, string $state): Builder
    {
        $live = fn (array $statuses) => fn ($m) => $m->selectRaw('1')->from('outreach_messages')
            ->whereColumn('outreach_messages.reply_id', 'outreach_replies.id')->whereIn('outreach_messages.status', $statuses);

        return match ($state) {
            'needed' => ReplyLetterRules::needingAnswer($q),
            'draft' => $q->whereExists($live([Message::DRAFT])),
            'queued' => $q->whereExists($live([Message::APPROVED, Message::SENDING])),
            default => $q->whereExists($live([Message::SENT, Message::REPLIED])),   // sent
        };
    }

    public function thread(Request $request, string $id): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::VIEW);
        $f = $request->validate(['contact_id' => ['nullable', 'uuid']]);

        return response()->json($this->inbox->thread($this->replies->thread($actor, $id, $f['contact_id'] ?? null), null, $actor));
    }
}
