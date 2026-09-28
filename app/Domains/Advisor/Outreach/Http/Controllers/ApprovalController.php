<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Http\OutreachPresenter;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\ApprovalPlanner;
use App\Domains\Advisor\Outreach\Services\ApprovalService;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Approval queue (viloyat) and message editing. */
class ApprovalController extends OutreachController
{
    public function __construct(
        OutreachGate $gate,
        OutreachPresenter $present,
        private readonly ApprovalService $approvals,
        private readonly ApprovalPlanner $planner,
    ) {
        parent::__construct($gate, $present);
    }

    /** Drafts of one view: today (default), upcoming or blocked — API-approvals-plan-board.md. */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::APPROVE);
        $f = $request->validate([
            'view' => ['nullable', Rule::in(ApprovalPlanner::VIEWS)],
            'country' => ['nullable', 'string', 'size:2'],
            'tier' => ['nullable', Rule::in(['A', 'B', 'C'])],
            'owner' => ['nullable', 'uuid'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.ApprovalService::BULK_MAX],
        ]);
        $view = $f['view'] ?? ApprovalPlanner::TODAY;
        $now = now();

        $page = $this->planner->query($actor, $view, $f, $now)
            ->with('contact.company.country')
            ->paginate($this->perPage($request, ApprovalService::BULK_MAX));

        $messages = $page->getCollection();
        $this->present->preloadNames([...$messages->pluck('approved_by_user_id'), ...$messages->pluck('rejected_by_user_id')]);
        $offset = ($page->currentPage() - 1) * $page->perPage();

        return response()->json([
            'data' => $messages->values()->map(fn (Message $m, int $i) => $this->present->message($m) + [
                'bucket' => $m->bucket,
                'kind' => $m->sequence_step > 1 ? 'follow_up' : 'first_letter',
                'due_at' => $m->scheduled_for?->toIso8601String(),
                'overdue_days' => $m->bucket === ApprovalPlanner::TODAY ? $this->planner->overdueDays($m->scheduled_for, $now) : 0,
                'rank' => $view === ApprovalPlanner::TODAY ? $offset + $i + 1 : null,
                'check' => $m->blocked_check,
            ])->all(),
            'meta' => $this->meta($page),
        ]);
    }

    /** Today's numbers and how many letters to approve today. */
    public function plan(Request $request): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::APPROVE);

        return response()->json($this->planner->plan($actor, [], now()));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['body_hash' => ['required', 'string', 'size:64']]);

        return $this->respond($this->approvals->approve($this->actor($request), $id, $data['body_hash']));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->respond($this->approvals->reject($this->actor($request), $id, $data['reason']));
    }

    public function edit(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:300'],
            'body' => ['required', 'string', 'max:20000'],
        ]);

        return $this->respond($this->approvals->edit($this->actor($request), $id, $data['subject'], $data['body']));
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.ApprovalService::BULK_MAX],
            'items.*.id' => ['required', 'uuid'],
            'items.*.body_hash' => ['required', 'string', 'size:64'],
        ]);

        return response()->json($this->approvals->bulkApprove($this->actor($request), $data['items']));
    }

    public function bulkReject(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.ApprovalService::BULK_MAX],
            'ids.*' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return response()->json($this->approvals->bulkReject($this->actor($request), $data['ids'], $data['reason']));
    }

    private function respond(Message $message): JsonResponse
    {
        return response()->json(['message' => $this->present->message($message->load('contact.company.country'))]);
    }
}
