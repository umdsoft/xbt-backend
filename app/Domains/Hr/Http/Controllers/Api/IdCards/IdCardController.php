<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Controllers\Api\IdCards;

use App\Domains\Hr\Http\Controllers\Api\HrController;
use App\Domains\Hr\Http\Requests\IdCards\IssueIdCardRequest;
use App\Domains\Hr\Http\Requests\IdCards\ListIdCardsRequest;
use App\Domains\Hr\Http\Requests\IdCards\RevokeIdCardRequest;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Services\IdCards\IdCardPresenter;
use App\Domains\Hr\Services\IdCards\IdCardService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class IdCardController extends HrController
{
    private const MAX_PER_PAGE = 100;

    private const DEFAULT_PER_PAGE = 25;

    public function __construct(private readonly IdCardService $service)
    {
    }

    public function employeeCards(Employee $employee): JsonResponse
    {
        $cards = IdCard::query()
            ->with(['employee', 'setting', 'hokimlik'])
            ->where('employee_id', $employee->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json(['cards' => $cards->map(fn (IdCard $c) => IdCardPresenter::card($c))->values()]);
    }

    public function issue(IssueIdCardRequest $request, Employee $employee): JsonResponse
    {
        $years = $request->validated('validity_years');
        $card = $this->service->issue($employee, $years !== null ? (int) $years : null, $this->actor());

        return response()->json([
            'message' => 'Хизмат гувоҳномаси берилди.',
            'card' => IdCardPresenter::card($card),
        ], 201);
    }

    public function revoke(RevokeIdCardRequest $request, IdCard $card): JsonResponse
    {
        $card = $this->service->revoke($card, $request->validated('status'), $request->validated('reason'), $this->actor());

        return response()->json([
            'message' => 'Гувоҳнома бекор қилинди.',
            'card' => IdCardPresenter::card($card),
        ]);
    }

    public function printed(IdCard $card): JsonResponse
    {
        $card = $this->service->markPrinted($card, $this->actor());

        return response()->json(['card' => IdCardPresenter::card($card)]);
    }

    public function index(ListIdCardsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), self::MAX_PER_PAGE));

        $query = IdCard::query()->with(['employee', 'setting', 'hokimlik'])
            ->when($filters['ids'] ?? null, fn (Builder $q, array $ids) => $q->whereIn('id', $ids))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->effectiveStatus($s))
            ->when($filters['department_id'] ?? null, fn (Builder $q, string $id) => $q->whereHas(
                'employee',
                fn (Builder $e) => $e->where('department_id', $id),
            ))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $this->applySearch($q, $s))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $page = $query->paginate($perPage)->through(fn (IdCard $c) => IdCardPresenter::listItem($c));

        return response()->json(['cards' => $page]);
    }

    public function logo(IdCard $card): BinaryFileResponse
    {
        return self::serveImage($card->setting?->logo_path);
    }

    /** Karta berilgan paytdagi imzo (snapshot). */
    public function signature(IdCard $card): BinaryFileResponse
    {
        return self::serveImage($card->snap_signature_path);
    }

    /** Karta berilgan paytdagi muhr (snapshot). */
    public function seal(IdCard $card): BinaryFileResponse
    {
        return self::serveImage($card->snap_seal_path);
    }

    public static function serveImage(?string $path): BinaryFileResponse
    {
        abort_if($path === null || $path === '', 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        // SVG ichidagi skriptni bloklash.
        return response()->file(Storage::disk('local')->path($path), [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function events(IdCard $card): JsonResponse
    {
        $events = $card->events()->with('user:id,name')->get()->map(fn ($e) => [
            'action' => $e->action,
            'note' => $e->note,
            'user_name' => $e->user?->name,
            'created_at' => $e->created_at?->toIso8601String(),
        ])->values();

        return response()->json(['events' => $events]);
    }

    private function applySearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $q) use ($like) {
            $q->where('card_number', 'ilike', $like)
                ->orWhere('snap_last_name', 'ilike', $like)
                ->orWhere('snap_first_name', 'ilike', $like)
                ->orWhere('snap_middle_name', 'ilike', $like);
        });
    }
}
