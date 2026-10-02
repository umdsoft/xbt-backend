<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Http\OutreachPresenter;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bulk review of the automatic sanctions screening's possible matches (owner decision 2026-10-02): the list, and
 * clearing the leads a person ticked. Only actors allowed to mark sanctions (viloyat); the permission is checked
 * before the input, so others always get the forbidden error.
 */
class SanctionsReviewController extends OutreachController
{
    public function __construct(
        OutreachGate $gate,
        OutreachPresenter $present,
        private readonly SanctionsReview $review,
    ) {
        parent::__construct($gate, $present);
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->review->authorize($actor);
        $f = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.SanctionsReview::PER_PAGE_MAX],
        ]);
        $page = (int) ($f['page'] ?? 1);
        $perPage = (int) ($f['per_page'] ?? SanctionsReview::PER_PAGE);

        $result = $this->review->page($actor, $page, $perPage);

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'total' => $result['total'],
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($result['total'] / $perPage)),
            ],
        ]);
    }

    public function clear(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->review->authorize($actor);
        // Each lead with the possible-match record its row showed: a newer screening skips it as `changed`.
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.SanctionsReview::BULK_MAX],
            'items.*' => ['required', 'array:company_id,record_id'],
            'items.*.company_id' => ['required', 'uuid', 'distinct'],
            'items.*.record_id' => ['required', 'uuid'],
            'confirm' => ['required', 'accepted'],
        ]);

        return response()->json($this->review->clear($actor, array_values($data['items'])));
    }
}
