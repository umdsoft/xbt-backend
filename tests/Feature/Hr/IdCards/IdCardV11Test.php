<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\IdCardSetting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Kontrakt v1.1: signer snapshot, logo_url + logo route, ids filtri. */
class IdCardV11Test extends IdCardTestCase
{
    private function setting(array $attrs, $root = null): IdCardSetting
    {
        return IdCardSetting::query()->create($attrs + ['hokimlik_id' => ($root ?? $this->rootA)->id]);
    }

    private function withQuery(string $path, string $query): string
    {
        $url = $this->url($path);

        return $url.(str_contains($url, '?') ? '&' : '?').$query;
    }

    public function test_issue_snapshots_signer_from_settings_and_later_changes_do_not_affect_card(): void
    {
        $this->asAdmin($this->rootA);
        $setting = $this->setting(['signer_title' => 'Раис', 'signer_name' => 'А. Каримов']);

        $card = $this->issueCard($this->employeeWithPhoto());
        $this->assertSame('Раис', $card['snap_signer_title']);
        $this->assertSame('А. Каримов', $card['snap_signer_name']);

        $setting->update(['signer_name' => 'Б. Алиев']);
        $this->getJson($this->url('id-cards'))->assertJsonPath('cards.data.0.snap_signer_name', 'А. Каримов');
    }

    public function test_issue_without_settings_row_uses_defaults(): void
    {
        $this->asAdmin($this->rootA);

        $card = $this->issueCard($this->employeeWithPhoto());

        $this->assertSame('HOKIM', $card['snap_signer_title']);
        $this->assertSame('', $card['snap_signer_name']);
        $this->assertNull($card['logo_url']);
    }

    public function test_logo_url_present_only_when_own_hokimlik_has_logo_and_logo_is_served(): void
    {
        $this->asAdmin($this->rootA);
        Storage::disk('local')->put('id-card-logos/a.png', 'logo-a-bytes');
        $this->setting(['logo_path' => 'id-card-logos/a.png']);

        $card = $this->issueCard($this->employeeWithPhoto());
        $this->assertSame('/api/hr/id-cards/'.$card['id'].'/logo', $card['logo_url']);

        $other = $this->insertCard($this->employeeWithPhoto($this->rootB));
        $list = $this->getJson($this->url('id-cards'))->json('cards.data');
        $this->assertSame($card['logo_url'], collect($list)->firstWhere('id', $card['id'])['logo_url']);

        $this->asAdmin($this->rootB);
        $this->getJson($this->url('id-cards'))->assertJsonPath('cards.data.0.logo_url', null);
        $this->getJson($this->url("id-cards/{$other->id}/logo"))->assertNotFound();

        $this->asAdmin($this->rootA);
        $response = $this->get($this->url("id-cards/{$card['id']}/logo"), ['Accept' => 'application/json']);
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_logo_404_when_file_missing_and_other_tenant_blocked(): void
    {
        $this->asAdmin($this->rootA);
        $this->setting(['logo_path' => 'id-card-logos/gone.png']);
        $card = $this->insertCard($this->employeeWithPhoto());

        $this->getJson($this->url("id-cards/{$card->id}/logo"))->assertNotFound();

        Storage::disk('local')->put('id-card-logos/gone.png', 'x');
        $this->withTenantScopeActive(function () use ($card) {
            $this->asAdmin($this->rootB);
            $this->getJson($this->url("id-cards/{$card->id}/logo"))->assertNotFound();
        });
    }

    public function test_ids_filter_returns_only_requested_cards(): void
    {
        $this->asAdmin($this->rootA);
        $a = $this->insertCard($this->employeeWithPhoto());
        $b = $this->insertCard($this->employeeWithPhoto());
        $this->insertCard($this->employeeWithPhoto());

        $res = $this->getJson($this->withQuery('id-cards', "ids={$a->id},{$b->id}"))->assertOk();

        $this->assertSame(2, $res->json('cards.total'));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($res->json('cards.data'), 'id'));

        $res = $this->getJson($this->withQuery('id-cards', "ids={$a->id}&status=revoked"))->assertOk();
        $this->assertSame(0, $res->json('cards.total'));
    }

    public function test_ids_filter_validation(): void
    {
        $this->asAdmin($this->rootA);

        $this->getJson($this->withQuery('id-cards', 'ids=abc'))->assertStatus(422)->assertJsonValidationErrors('ids.0');
        $many = implode(',', array_map(fn () => (string) Str::uuid(), range(1, 101)));
        $this->getJson($this->withQuery('id-cards', "ids={$many}"))->assertStatus(422)->assertJsonValidationErrors('ids');
        $ok = implode(',', array_map(fn () => (string) Str::uuid(), range(1, 100)));
        $this->getJson($this->withQuery('id-cards', "ids={$ok}"))->assertOk()->assertJsonPath('cards.total', 0);
    }
}
