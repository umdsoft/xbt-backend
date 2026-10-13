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

        return $this->payload($actor, $this->requests->current(Carbon::now()));
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $result = $this->requests->ask($actor, Carbon::now());

        return $this->payload($actor, $result['request']);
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
    private function payload(Actor $actor, ?array $current): JsonResponse
    {
        return response()->json(['request' => $current, 'needs_answer' => $this->needsAnswer($actor)]);
    }

    private function needsAnswer(Actor $actor): int
    {
        return ReplyLetterRules::needingAnswer($this->replies->writeScope($actor))->count();
    }
}
