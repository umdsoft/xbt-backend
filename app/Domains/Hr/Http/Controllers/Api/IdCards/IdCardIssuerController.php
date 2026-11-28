<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Controllers\Api\IdCards;

use App\Domains\Hr\Http\Controllers\Api\HrController;
use App\Domains\Hr\Http\Requests\IdCards\CandidatesIdCardsRequest;
use App\Domains\Hr\Http\Requests\IdCards\IssueBatchIdCardsRequest;
use App\Domains\Hr\Http\Requests\IdCards\RenewIdCardsRequest;
use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Services\IdCards\IdCardPresenter;
use App\Domains\Hr\Services\IdCards\IdCardService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * v1.3: guvohnoma beruvchi ish stoli — hisoblagichlar, berilmaganlar, ommaviy yangilash/berish.
 */
class IdCardIssuerController extends HrController
{
    private const MAX_PER_PAGE = 100;

    private const DEFAULT_PER_PAGE = 25;

    public function __construct(private readonly IdCardService $service)
    {
    }

    public function stats(): JsonResponse
    {
        $today = today()->toDateString();
        $until = today()->addDays(IdCard::warningDays())->toDateString();

        $row = IdCard::query()->toBase()->selectRaw(
            "count(*) filter (where status = 'active' and expires_at >= ?) as active,"
            ." count(*) filter (where status = 'active' and expires_at >= ? and expires_at <= ?) as expiring,"
            ." count(*) filter (where status = 'active' and expires_at < ?) as expired,"
            ." count(*) filter (where status = 'revoked') as revoked,"
            ." count(*) filter (where status = 'lost') as lost",
            [$today, $today, $until, $today],
        )->first();

        return response()->json(['stats' => [
            'active' => (int) $row->active,
            'expiring' => (int) $row->expiring,
            'expired' => (int) $row->expired,
            'revoked' => (int) $row->revoked,
            'lost' => (int) $row->lost,
            'without_card' => $this->withoutActiveCard()->count(),
            'warning_days' => IdCard::warningDays(),
        ]]);
    }

    public function candidates(CandidatesIdCardsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), self::MAX_PER_PAGE));

        $query = $this->withoutActiveCard()
            ->when($filters['search'] ?? null, function (Builder $q, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->where('last_name_cyr', 'ilike', $like)
                    ->orWhere('first_name_cyr', 'ilike', $like)
                    ->orWhere('middle_name_cyr', 'ilike', $like));
            })
            ->orderBy('last_name_cyr')
            ->orderBy('first_name_cyr')
            ->orderBy('id');

        $page = $query->paginate($perPage);
        $employees = $page->getCollection();

        $names = Department::query()
            ->whereIn('id', $employees->pluck('hokimlik_id')->filter()->unique()->all())
            ->pluck('name_cyr', 'id');
        $lastCards = $this->lastCards($employees->pluck('id')->all());

        $page->setCollection($employees->map(function (Employee $e) use ($names, $lastCards) {
            $last = $lastCards[$e->id] ?? null;

            return [
                'id' => $e->id,
                'last_name_cyr' => $e->last_name_cyr,
                'first_name_cyr' => $e->first_name_cyr,
                'middle_name_cyr' => $e->middle_name_cyr,
                'current_position' => $e->current_position,
                'hokimlik_id' => $e->hokimlik_id,
                'hokimlik_name' => $names[$e->hokimlik_id] ?? null,
                'has_photo' => $this->hasPhoto($e),
                'last_card' => $last === null ? null : [
                    'card_number' => $last->card_number,
                    'effective_status' => $last->effectiveStatus(),
                    'expires_at' => $last->expires_at->format('Y-m-d'),
                ],
            ];
        })->values());

        return response()->json(['employees' => $page]);
    }

    public function renew(RenewIdCardsRequest $request): JsonResponse
    {
        $result = $this->service->renewMany($request->validated('card_ids'), $this->actor());

        return response()->json([
            'renewed' => array_map(fn (IdCard $c) => IdCardPresenter::card($c), $result['renewed']),
            'skipped' => $result['skipped'],
        ]);
    }

    public function issueBatch(IssueBatchIdCardsRequest $request): JsonResponse
    {
        $years = $request->validated('validity_years');
        $result = $this->service->issueBatch(
            $request->validated('employee_ids'),
            $years !== null ? (int) $years : null,
            $this->actor(),
        );

        return response()->json([
            'issued' => array_map(fn (IdCard $c) => IdCardPresenter::card($c), $result['issued']),
            'skipped' => $result['skipped'],
        ]);
    }

    /** Arxivda bo'lmagan va amaldagi (muddati o'tmagan) kartasi yo'q xodimlar. */
    private function withoutActiveCard(): Builder
    {
        $cards = (new IdCard)->getTable();
        $employees = (new Employee)->getTable();

        return Employee::query()->whereNotExists(function ($q) use ($cards, $employees) {
            $q->select(DB::raw(1))->from($cards)
                ->whereColumn("{$cards}.employee_id", "{$employees}.id")
                ->where("{$cards}.status", IdCard::STATUS_ACTIVE)
                ->whereDate("{$cards}.expires_at", '>=', today());
        });
    }

    /**
     * Har xodimning oxirgi kartasi.
     *
     * @param  array<int, string>  $employeeIds
     * @return array<string, IdCard>
     */
    private function lastCards(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $last = [];
        $cards = IdCard::query()->with('employee')
            ->whereIn('employee_id', $employeeIds)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();
        foreach ($cards as $card) {
            $last[$card->employee_id] ??= $card;
        }

        return $last;
    }

    private function hasPhoto(Employee $employee): bool
    {
        $path = $employee->photo_path;

        return $path !== null && $path !== '' && Storage::disk('local')->exists($path);
    }
}
