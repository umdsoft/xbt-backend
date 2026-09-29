<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which leads each pipeline step works on (spec 2026-09-29 §4.1). Shared by
 * the steps and the status panel. No ordering here so count() stays valid.
 */
final class PipelineQueries
{
    /** @return Builder<Company> */
    public function toVerify(): Builder
    {
        return Company::query()
            ->where('stage', Stage::FOUND)
            ->whereNull('pipeline_parked_at')
            ->whereHas('contacts', fn (Builder $c) => $c->active()->where('email_status', 'verified'));
    }

    /** @return Builder<Company> */
    public function toFacts(): Builder
    {
        return $this->ready()->whereNull('facts');
    }

    /** @return Builder<Company> */
    public function toDraft(): Builder
    {
        return $this->ready()
            ->whereNotNull('facts')
            ->where('sanctions_status', 'clear')
            ->whereHas('contacts', fn (Builder $c) => $c->active()->where('email_status', 'verified')->whereNotNull('email'))
            ->whereDoesntHave('contacts.messages');
    }

    /** @return Builder<Company> ready and with facts, but the sanctions check is not `clear` yet */
    public function waitingSanctions(): Builder
    {
        return $this->ready()->whereNotNull('facts')->where('sanctions_status', '!=', 'clear')->whereDoesntHave('contacts.messages');
    }

    /** @return Builder<Company> */
    public function parked(): Builder
    {
        return Company::query()->whereNotNull('pipeline_parked_at');
    }

    /** @return Builder<Company> verified A/B leads in an allowed country that nobody parked */
    private function ready(): Builder
    {
        return Company::query()
            ->where('stage', Stage::VERIFIED)
            ->whereIn('tier', ['A', 'B'])
            ->whereNull('pipeline_parked_at')
            ->whereHas('country', fn (Builder $k) => $k->where('excluded', false));
    }
}
