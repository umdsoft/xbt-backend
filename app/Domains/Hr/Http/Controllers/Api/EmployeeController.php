<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Controllers\Api;

use App\Domains\Hr\Actions\Employees\CreateEmployeeAction;
use App\Domains\Hr\Actions\Employees\DeleteEmployeeAction;
use App\Domains\Hr\Actions\Employees\UpdateEmployeeAction;
use App\Domains\Hr\Actions\Relatives\SaveRelativesAction;
use App\Domains\Hr\Actions\WorkHistory\SaveWorkHistoryAction;
use App\Domains\Hr\DTOs\EmployeeDTO;
use App\Domains\Hr\Http\Requests\SaveRelativesRequest;
use App\Domains\Hr\Http\Requests\SaveWorkHistoryRequest;
use App\Domains\Hr\Http\Requests\StoreEmployeeRequest;
use App\Domains\Hr\Http\Requests\UpdateEmployeeRequest;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Repositories\Contracts\EmployeeRepositoryInterface;
use App\Domains\Hr\Services\EmployeeTenantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EmployeeController extends HrController
{
    public function __construct(
        private EmployeeRepositoryInterface $repository,
    ) {
    }

    private const MAX_PER_PAGE = 100;

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $filterKeys = ['search', 'department_id', 'education_level', 'nationality', 'birth_district_id', 'specialty', 'trashed'];

        // Arxiv ro'yxati — faqat kadrlar.delete huquqi bilan.
        if ($request->input('trashed') === 'only') {
            abort_unless($this->hr()->can('kadrlar.delete'), 403, 'Архивни кўриш учун рухсат йўқ.');
        }

        $employees = $this->repository->paginate(
            filters: $request->only($filterKeys),
            perPage: max(1, min((int) $request->input('per_page', 25), self::MAX_PER_PAGE)),
        );

        return response()->json([
            'employees' => $employees,
            'filters' => $request->only($filterKeys),
        ]);
    }

    public function store(
        StoreEmployeeRequest $request,
        CreateEmployeeAction $action,
        SaveWorkHistoryAction $saveWorkHistory,
        SaveRelativesAction $saveRelatives,
        EmployeeTenantService $tenantService,
    ): JsonResponse {
        $validated = $request->validated();

        // hokimlik_id hech qachon NULL bo'lmaydi — fayl yuklashdan OLDIN aniqlanadi (422 bo'lsa orphan fayl qolmasin).
        $hokimlikId = $tenantService->resolveForCreate($validated['department_id'] ?? null);

        // Расм юклаш — МАХФИЙ (private/local) дискда, авторизацияланган маршрут орқали берилади.
        if ($request->hasFile('photo')) {
            $validated['photo_path'] = $request->file('photo')->store('employee-photos', 'local');
        }

        $dto = EmployeeDTO::fromArray($validated);

        // Ходим + меҳнат фаолияти + қариндошлар — битта транзаксияда.
        $workHistory = $validated['work_history'] ?? [];
        $relatives = $validated['relatives'] ?? [];

        try {
            $employee = DB::connection('hr')->transaction(function () use ($dto, $hokimlikId, $workHistory, $relatives, $action, $saveWorkHistory, $saveRelatives): Employee {
                $employee = $action->execute($dto, $hokimlikId);

                if (is_array($workHistory) && count($workHistory) > 0) {
                    $saveWorkHistory->execute($employee, $workHistory);
                }

                if (is_array($relatives) && count($relatives) > 0) {
                    $saveRelatives->execute($employee, $relatives);
                }

                return $employee;
            });
        } catch (\Throwable $e) {
            if (isset($validated['photo_path'])) {
                Storage::disk('local')->delete($validated['photo_path']);
            }

            throw $e;
        }

        return response()->json([
            'message' => 'Ходим муваффақиятли яратилди.',
            'employee' => $employee->fresh(['department', 'position', 'birthRegion', 'birthDistrict']),
        ], 201);
    }

    public function show(Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        // Arxivdagi (soft-deleted) xodimni ko'rish — qayta tiklash huquqi (kadrlar.delete) bilan.
        if ($employee->trashed()) {
            $this->authorize('restore', $employee);
        }

        $employee->load(['workHistory', 'relatives', 'department', 'position', 'birthRegion', 'birthDistrict']);

        return response()->json([
            'employee' => $employee,
        ]);
    }

    /**
     * Таҳрирлаш формаси учун ходим — махфий майдонлар очиқ (битта авторизацияланган ёзув).
     */
    public function edit(Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        $employee->load(['department', 'position', 'birthRegion', 'birthDistrict', 'workHistory', 'relatives']);
        $employee->makeVisible(['jshshir', 'passport_series', 'passport_number']);

        return response()->json([
            'employee' => $employee,
        ]);
    }

    /**
     * Атомар таҳрир: ходим + (флаг билан) меҳнат фаолияти ва қариндошлар — битта `hr` транзаксияда.
     * `work_history_present=1` / `relatives_present=1` юборилса рўйхат алмаштирилади
     * (0 қатор = ҳаммасини ўчириш); флаг йўқ бўлса — рўйхат тегилмайди.
     */
    public function update(
        UpdateEmployeeRequest $request,
        Employee $employee,
        UpdateEmployeeAction $action,
        SaveWorkHistoryAction $saveWorkHistory,
        SaveRelativesAction $saveRelatives,
    ): JsonResponse {
        $this->authorize('update', $employee);

        $validated = $request->validated();
        $oldPhoto = $employee->photo_path;

        // Расм юклаш — МАХФИЙ (private/local) дискда. Янги расм бўлмаса, мавжуди сақланади.
        $newPhoto = $request->hasFile('photo')
            ? $request->file('photo')->store('employee-photos', 'local')
            : null;
        $validated['photo_path'] = $newPhoto ?? $employee->photo_path;

        $dto = EmployeeDTO::fromArray($validated);
        $replaceWorkHistory = $request->boolean('work_history_present');
        $replaceRelatives = $request->boolean('relatives_present');

        try {
            $updated = DB::connection('hr')->transaction(function () use (
                $employee, $dto, $validated, $replaceWorkHistory, $replaceRelatives,
                $action, $saveWorkHistory, $saveRelatives,
            ): Employee {
                $updated = $action->execute($employee->id, $dto);

                if ($replaceWorkHistory) {
                    $saveWorkHistory->execute($updated, array_values($validated['work_history'] ?? []));
                }

                if ($replaceRelatives) {
                    $saveRelatives->execute($updated, array_values($validated['relatives'] ?? []));
                }

                return $updated;
            });
        } catch (\Throwable $e) {
            if ($newPhoto !== null) {
                Storage::disk('local')->delete($newPhoto);
            }

            throw $e;
        }

        // Эски расмни ўчириш (янгиси юкланган ва транзаксия муваффақиятли) — orphan файллар қолмаслиги учун.
        if ($newPhoto !== null && $oldPhoto && $oldPhoto !== $newPhoto) {
            Storage::disk('local')->delete($oldPhoto);
        }

        if ($replaceWorkHistory || $replaceRelatives) {
            $updated->load(['workHistory', 'relatives']);
        }

        return response()->json([
            'message' => 'Ходим маълумотлари янгиланди.',
            'employee' => $updated,
        ]);
    }
    public function destroy(Employee $employee, DeleteEmployeeAction $action): JsonResponse
    {
        $this->authorize('delete', $employee);

        $action->execute($employee->id, $this->actor());

        return response()->json([
            'message' => 'Ходим архивга ўтказилди.',
        ]);
    }

    /**
     * Архивдан қайта тиклаш (soft-delete'ни бекор қилиш). kadrlar.delete + tenant текшируви (policy).
     */
    public function restore(Employee $employee): JsonResponse
    {
        $this->authorize('restore', $employee);

        if (! $employee->trashed()) {
            return response()->json(['message' => 'Ходим архивда эмас.'], 409);
        }

        $this->repository->restore($employee->id);

        return response()->json([
            'message' => 'Ходим архивдан қайта тикланди.',
            'employee' => $employee->fresh(['department', 'position', 'birthRegion', 'birthDistrict']),
        ]);
    }

    /**
     * Ходим расмини авторизация билан бериш (public диск ўрнига).
     */
    public function photo(Employee $employee): BinaryFileResponse
    {
        $this->authorize('view', $employee);

        abort_if($employee->photo_path === null || $employee->photo_path === '', 404);
        abort_unless(Storage::disk('local')->exists($employee->photo_path), 404);

        return response()->file(Storage::disk('local')->path($employee->photo_path));
    }

    /**
     * 3-блок: Меҳнат фаолиятини сақлаш.
     */
    public function saveWorkHistory(
        SaveWorkHistoryRequest $request,
        Employee $employee,
        SaveWorkHistoryAction $action,
    ): JsonResponse {
        $this->authorize('update', $employee);

        $action->execute($employee, $request->validated('work_history'));

        return response()->json([
            'message' => 'Меҳнат фаолияти сақланди.',
            'employee' => $employee->fresh(['workHistory']),
        ]);
    }

    /**
     * 4-блок: Яқин қариндошларни сақлаш.
     */
    public function saveRelatives(
        SaveRelativesRequest $request,
        Employee $employee,
        SaveRelativesAction $action,
    ): JsonResponse {
        $this->authorize('update', $employee);

        $action->execute($employee, $request->validated('relatives'));

        return response()->json([
            'message' => 'Қариндошлар маълумотлари сақланди.',
            'employee' => $employee->fresh(['relatives']),
        ]);
    }
}
