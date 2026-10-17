<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Http\OutreachPresenter;
use App\Domains\Advisor\Outreach\Mcp\McpSession;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\ReplyLetters\ReplyDraftRequest;
use App\Domains\Advisor\Outreach\Services\ReplyLetters\ReplyLetterRules;
use App\Domains\Advisor\Outreach\Services\ReplyService;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * «AI билан жавоб тайёрлаш» (ReplyDraftRequest).
 *
 *   UI (Sanctum, outreach.approve)   GET|POST /advisor/outreach/replies/draft-request   status | ask
 *   PC (outreach MCP token, approve) GET  /outreach/agent/reply-draft-request           cheap poll
 *                                    POST /outreach/agent/reply-draft-request/take      take it, or 409
 * Finishing is the MCP tool finish_reply_draft_request.
 */
class ReplyDraftRequestController extends OutreachController
{
    public function __construct(
        OutreachGate $gate,
        OutreachPresenter $present,
        private readonly ReplyDraftRequest $requests,
        private readonly ReplyService $replies,
    ) {
        parent::__construct($gate, $present);
    }

    public function show(Request $request): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::APPROVE);
        $f = $request->validate(['reply_id' => ['nullable', 'uuid']]);

        return $this->payload($actor, $this->requests->current(Carbon::now()), $f['reply_id'] ?? null);
    }

    /** `reply_id` (optional): ask Claude for this one reply only («AI билан ёзиш»); it must be a reply the user may act on. */
    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $f = $request->validate(['reply_id' => ['nullable', 'uuid']]);
        $replyId = $f['reply_id'] ?? null;
        if ($replyId !== null) {
            $this->gate->require($actor, OutreachGate::APPROVE);
            $this->replies->find($actor, $replyId, forWrite: true);   // not_found for a reply of someone else's lead
        }
        $result = $this->requests->ask($actor, Carbon::now(), $replyId);

        return $this->payload($actor, $result['request'], $replyId);
    }

    public function poll(McpSession $session): JsonResponse
    {
        $actor = $session->actor();
        $this->gate->require($actor, OutreachGate::APPROVE);
        $current = $this->requests->current(Carbon::now());
        $pending = $current !== null && $current['status'] === ReplyDraftRequest::PENDING;

        return response()->json([
            'pending' => $pending,
            'id' => $pending ? $current['id'] : null,
            'status' => $current['status'] ?? null,
            // null = every reply that needs an answer; else draft only these
            'reply_ids' => $pending ? ($current['reply_ids'] ?? null) : null,
            'needs_answer_count' => $pending ? $this->needsAnswer($actor) : null,
        ]);
    }

    public function take(McpSession $session): JsonResponse
    {
        $actor = $session->actor();
        $taken = $this->requests->take($actor, Carbon::now());
        if ($taken === null) {
            return response()->json([
                'message' => 'No pending request.',
                'status' => $this->requests->current(Carbon::now())['status'] ?? null,
            ], 409);
        }

        return response()->json(['request' => $taken, 'needs_answer_count' => $this->needsAnswer($actor)]);
    }

    /** @param  array<string, mixed>|null  $current */
    private function payload(Actor $actor, ?array $current, ?string $replyId = null): JsonResponse
    {
        return response()->json(['request' => $current, 'needs_answer' => $this->needsAnswer($actor)]
            + ($replyId === null ? [] : ['reply_status' => $this->requests->replyStatus($replyId, Carbon::now())]));
    }

    private function needsAnswer(Actor $actor): int
    {
        return ReplyLetterRules::needingAnswer($this->replies->writeScope($actor))->count();
    }
}
