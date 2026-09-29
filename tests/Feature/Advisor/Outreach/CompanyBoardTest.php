<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Support\Stage;

/**
 * The Kanban board: one column per stage with a count, the best leads first,
 * and the stages a person may drag a lead to (API-approvals-plan-board.md).
 */
class CompanyBoardTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach';

    public function test_board_has_every_stage_with_counts_targets_and_best_leads_first(): void
    {
        $owner = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $noScore = $this->company($owner, $at + ['name' => 'NoScore']);
        $mid = $this->company($owner, $at + ['name' => 'Mid', 'icp_score' => 60, 'tier' => 'B']);
        $top = $this->company($owner, $at + ['name' => 'Top', 'icp_score' => 80, 'tier' => 'A']);
        $this->company($owner, $at + ['stage' => Stage::VERIFIED, 'icp_score' => 50, 'tier' => 'B']);

        $columns = collect($this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/companies/board?per_stage=2&country='.$country->code)->assertOk()->json('columns'))
            ->keyBy('stage');

        $this->assertSame(Stage::all(), $columns->keys()->all(), 'every stage, in pipeline order');
        $this->assertSame(3, $columns['found']['count']);
        $this->assertSame([$top->id, $mid->id], array_column($columns['found']['items'], 'id'), 'score desc, unscored last, per_stage cap');
        $this->assertSame(Stage::nextFor(Stage::FOUND, Stage::VIA_UI), $columns['found']['next_stages']);
        $this->assertSame(1, $columns['verified']['count']);
        $this->assertSame(0, $columns['meeting_done']['count']);
        $this->assertSame([], $columns['meeting_done']['items']);

        // "Load more" continues in the same order.
        $more = $this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/companies?stage=found&per_page=2&page=2&country='.$country->code)->assertOk()->json('data');
        $this->assertSame([$noScore->id], array_column($more, 'id'));
    }

    public function test_board_and_list_filter_by_industry(): void
    {
        $owner = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $game = $this->company($owner, $at + ['industry' => 'gamedev']);
        $this->company($owner, $at + ['industry' => 'outsourcing']);

        $board = $this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/companies/board?industry=gamedev&country='.$country->code)->assertOk()->json('columns');
        $this->assertSame([$game->id], array_column(collect($board)->firstWhere('stage', 'found')['items'], 'id'));

        $list = $this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/companies?industry=gamedev&country='.$country->code)->assertOk()->json('data');
        $this->assertSame([$game->id], array_column($list, 'id'));
    }

    public function test_stats_are_split_by_tier(): void
    {
        $owner = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $this->company($owner, $at + ['tier' => 'A', 'icp_score' => 80]);
        $this->company($owner, $at + ['tier' => 'A', 'icp_score' => 75]);
        $this->company($owner, $at + ['tier' => 'B', 'icp_score' => 55]);
        $this->company($owner, $at);   // unscored leads default to tier C

        $found = collect($this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/stats?wave='.$country->wave)->assertOk()->json('by_tier'))
            ->pluck('found', 'tier')->all();

        $this->assertEquals(['A' => 2, 'B' => 1, 'C' => 1], $found);
    }
}
