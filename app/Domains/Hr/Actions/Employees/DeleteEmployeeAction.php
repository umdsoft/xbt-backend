<?php

declare(strict_types=1);

namespace App\Domains\Hr\Actions\Employees;

use App\Domains\Hr\Models\HrProfile;
use App\Domains\Hr\Repositories\Contracts\EmployeeRepositoryInterface;
use App\Domains\Hr\Services\IdCards\IdCardService;
use Illuminate\Support\Facades\DB;

class DeleteEmployeeAction
{
    public function __construct(
        private EmployeeRepositoryInterface $repository,
        private IdCardService $idCards,
    ) {}

    /**
     * Soft delete — TT бўлим 4.4: ҳақиқий ўчириш йўқ.
     * Фаол хизмат гувоҳномаси шу транзакцияда бекор қилинади.
     */
    public function execute(string $id, HrProfile $actor): bool
    {
        return DB::connection('hr')->transaction(function () use ($id, $actor): bool {
            $deleted = $this->repository->delete($id);
            $this->idCards->revokeForArchivedEmployee($id, $actor);

            return $deleted;
        });
    }
}
