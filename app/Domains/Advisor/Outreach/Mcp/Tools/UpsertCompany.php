<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Mcp\Tools;

use App\Domains\Advisor\Outreach\Mcp\OutreachTool;
use App\Domains\Advisor\Outreach\Services\CompanyService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('upsert_company')]
#[Description('Create or update a lead (foreign IT company), matched by normalized domain. Companies from excluded or non-target countries are rejected (reason country_excluded / country_unknown); companies of blocked countries (Russia, Belarus) are never accepted (reason country_blocked). A domain owned by another advisor returns reason duplicate with the owner name. ICP score and tier are computed by the server from employees, industry, has_offshore_center, open_roles_6m, client_regions and languages: fill all you know, or the lead scores 0 (tier C). Stage, owner and the sanctions status cannot be set here (sending sanctions_status is refused with reason sanctions_read_only): the server screens sanctions itself, and mark_sanctions records a person\'s decision.')]
#[IsIdempotent]
class UpsertCompany extends OutreachTool
{
    public function handle(Request $request, CompanyService $companies): Response
    {
        $data = $request->validate(CompanyService::rules());

        return $this->write(function () use ($companies, $data): array {
            $result = $companies->upsert($this->actor(), $data);

            return [
                'created' => $result['created'],
                'company' => $this->present()->companyRow($result['company']->load('country')),
            ];
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return self::properties($schema);
    }

    /**
     * Company fields, shared with upsert_companies.
     *
     * @return array<string, mixed>
     */
    public static function properties(JsonSchema $schema): array
    {
        return [
            'domain' => $schema->string()->description('Company website domain, e.g. acme.com (URL accepted, normalized).')->required(),
            'name' => $schema->string()->description('Company name. Required when creating.'),
            'country_code' => $schema->string()->description('ISO 3166-1 alpha-2 of the headquarters. Required when creating.'),
            'region_city' => $schema->string(),
            'employees' => $schema->integer()->min(0),
            'industry' => $schema->string()->enum(CompanyService::INDUSTRIES)->description(
                'Pick by main revenue: outsourcing = custom development / IT services for clients; '
                .'bpo_kpo = business or knowledge process outsourcing (support, back office, data, QA-as-a-service); '
                .'logistics_dispatch = freight dispatch and logistics operations; agro_it = agritech; gamedev = game studios; '
                .'software = sells its own software product (SaaS/licences); other = none of these.'
            ),
            'has_offshore_center' => $schema->boolean()->description('Already runs an offshore/nearshore delivery center.'),
            'open_roles_6m' => $schema->integer()->min(0)->description('Open engineering roles in the last 6 months.'),
            'client_regions' => $schema->array()->items($schema->string()->enum(CompanyService::CLIENT_REGIONS)),
            'languages' => $schema->array()->items($schema->string())->description('Working languages, ISO 639-1 (en, ru, tr...).'),
            'source' => $schema->string()->description('Where the lead was found (URL or source name).'),
            'export_contract_usd' => $schema->integer()->min(0),
            'parent_revenue_usd' => $schema->integer()->min(0),
        ];
    }
}
