<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** The pipeline panel on the Sending page (spec 2026-09-29 §7). */
final class PipelineStatus
{
    private const PARKED_LIST = 50;

    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly PipelineHealth $health,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function summary(Carbon $now): array
    {
        // created_at holds UTC without a zone: compare with the Tashkent midnight in UTC.
        $todayUtc = $now->copy()->setTimezone('Asia/Tashkent')->startOfDay()->utc()->format('Y-m-d H:i:s');
        $local = fn () => Message::query()->where('drafted_by', 'local_ai')->where('sequence_step', 1);

        return [
            'enabled' => (bool) config('outreach.pipeline.enabled'),
            'node' => $this->health->get(),
            'queue' => [
                'to_verify' => $this->queries->toVerify()->count(),
                'to_facts' => $this->queries->toFacts()->count(),
                'waiting_sanctions' => $this->queries->waitingSanctions()->count(),
                'waiting_template' => $this->queries->waitingTemplate()->count(),
                'to_draft' => $this->queries->toDraft()->count(),
            ],
            'drafted_today' => $local()->where('created_at', '>=', $todayUtc)->count(),
            'drafted_total' => $local()->count(),
            'draft_limit' => (int) config('outreach.pipeline.draft_limit', 30),
            'templates' => [
                'available' => LetterTemplates::LANGUAGES,
                'approved' => LetterTemplates::approvedLanguages(),
                // letter language => draftable leads waiting for that language's approval
                'waiting' => (object) $this->queries->waitingTemplateByLanguage(),
            ],
            'parked' => $this->queries->parked()->orderByDesc('pipeline_parked_at')->limit(self::PARKED_LIST)
                ->get(['id', 'name', 'pipeline_error', 'pipeline_parked_at'])
                ->map(fn (Company $c): array => [
                    'company_id' => $c->id,
                    'name' => $c->name,
                    'error' => $c->pipeline_error,
                    'parked_at' => $c->pipeline_parked_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /** @return array{company_id: string, name: string} */
    public function retry(Actor $actor, string $companyId): array
    {
        $company = Str::isUuid($companyId) ? Company::query()->find($companyId) : null;
        if ($company === null) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Лид топилмади.');
        }

        $company->forceFill([
            'pipeline_parked_at' => null, 'pipeline_attempts' => 0, 'pipeline_error' => null, 'pipeline_tried_at' => null,
        ])->save();
        $this->audit->log($actor, 'pipeline.retry', 'company', $company->id);

        return ['company_id' => $company->id, 'name' => (string) $company->name];
    }
}
