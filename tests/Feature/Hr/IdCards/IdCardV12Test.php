<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Models\IdCardSetting;
use App\Domains\Hr\Services\IdCards\UzLatinTransliterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/** Kontrakt v1.2: lotin snapshot, imzo/muhr, karta raqami prefiksi, yangi sozlamalar. */
class IdCardV12Test extends IdCardTestCase
{
    private const HEADERS = ['Accept' => 'application/json'];

    /** @param array<string, mixed> $fields */
    private function upload(array $fields): TestResponse
    {
        return $this->post($this->url('id-card-settings'), $fields, self::HEADERS);
    }

    public function test_issue_fills_latin_snapshot_by_transliteration(): void
    {
        $this->asAdmin($this->rootA);

        $card = $this->issueCard($this->employeeWithPhoto());

        $this->assertSame('Sinovov', $card['snap_last_name_lat']);
        $this->assertSame('Test', $card['snap_first_name_lat']);
        $this->assertSame('Eduardovich', $card['snap_middle_name_lat']);
        $this->assertSame('bosh mutaxassis', $card['snap_position_lat']);
        $this->assertSame(UzLatinTransliterator::transliterate($this->childA->name_cyr), $card['snap_department_lat']);
        $this->assertSame(UzLatinTransliterator::transliterate($this->rootA->name_cyr), $card['snap_organization_lat']);
        $this->assertSame('Xorazm viloyati, Urganch shahri, H.Olimjon ko‘chasi, 1-uy', $card['address']);
        $this->assertSame('+998 62 222 11 11', $card['phone']);
        $this->assertSame('www.xorazm.uz', $card['website']);
        $this->assertNull($card['signature_url']);
        $this->assertNull($card['seal_url']);
    }

    public function test_employee_latin_fields_take_precedence(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto(null, [
            'last_name_lat' => 'Sinovv', 'first_name_lat' => 'Tesst', 'middle_name_lat' => null,
        ]);

        $card = $this->issueCard($employee);

        $this->assertSame('Sinovv', $card['snap_last_name_lat']);
        $this->assertSame('Tesst', $card['snap_first_name_lat']);
        $this->assertSame('Eduardovich', $card['snap_middle_name_lat']); // bo'sh -> transliteratsiya
    }

    public function test_latin_organization_title_is_used_as_is(): void
    {
        $this->asAdmin($this->rootA);
        $this->postJson($this->url('id-card-settings'), ['organization_title' => 'Xorazm viloyati hokimligi'])->assertOk();

        $card = $this->issueCard($this->employeeWithPhoto());

        $this->assertSame('Xorazm viloyati hokimligi', $card['snap_organization_lat']);
        $this->assertSame('Xorazm viloyati hokimligi', $card['snap_organization']);
    }

    public function test_cyrillic_organization_title_is_transliterated(): void
    {
        $this->asAdmin($this->rootA);
        $this->postJson($this->url('id-card-settings'), ['organization_title' => 'Хоразм вилояти ҳокимлиги'])->assertOk();

        $card = $this->issueCard($this->employeeWithPhoto());

        $this->assertSame('Хоразм вилояти ҳокимлиги', $card['snap_organization']);
        $this->assertSame('Xorazm viloyati hokimligi', $card['snap_organization_lat']);
    }

    public function test_card_number_uses_prefix_from_settings_and_global_sequence(): void
    {
        $this->asAdmin($this->rootA);
        $this->postJson($this->url('id-card-settings'), ['card_number_prefix' => 'ABC'])->assertOk()
            ->assertJsonPath('settings.card_number_prefix', 'ABC');

        $a = $this->issueCard($this->employeeWithPhoto());
        $b = $this->issueCard($this->employeeWithPhoto());

        $this->assertMatchesRegularExpression('/^ABC-\d{5}$/', $a['card_number']);
        $this->assertSame((int) substr($a['card_number'], 4) + 1, (int) substr($b['card_number'], 4));
    }

    public function test_settings_validate_new_fields(): void
    {
        $this->asAdmin($this->rootA);

        $this->postJson($this->url('id-card-settings'), ['card_number_prefix' => 'a b'])->assertStatus(422)->assertJsonValidationErrors('card_number_prefix');
        $this->postJson($this->url('id-card-settings'), ['address' => ''])->assertStatus(422)->assertJsonValidationErrors('address');
        $this->upload(['signature' => UploadedFile::fake()->create('x.exe', 10, 'application/octet-stream')])
            ->assertStatus(422)->assertJsonValidationErrors('signature');
        $this->upload(['seal' => UploadedFile::fake()->image('big.png')->size(2048)])
            ->assertStatus(422)->assertJsonValidationErrors('seal');
    }

    public function test_new_settings_fields_persist(): void
    {
        $this->asAdmin($this->rootA);

        $this->postJson($this->url('id-card-settings'), ['address' => 'Manzil 1', 'phone' => '+998 90 000 00 00', 'website' => 'x.uz'])
            ->assertOk()
            ->assertJsonPath('settings.address', 'Manzil 1')
            ->assertJsonPath('settings.phone', '+998 90 000 00 00')
            ->assertJsonPath('settings.website', 'x.uz');
    }

    public function test_signature_and_seal_upload_are_served_and_snapshotted_on_issue(): void
    {
        $this->asAdmin($this->rootA);
        $this->upload([
            'signature' => UploadedFile::fake()->image('imzo.png', 50, 20),
            'seal' => UploadedFile::fake()->image('muhr.png', 40, 40),
        ])->assertOk()
            ->assertJsonPath('settings.signature_url', '/api/hr/id-card-settings/signature')
            ->assertJsonPath('settings.seal_url', '/api/hr/id-card-settings/seal');
        $this->assertCount(1, Storage::disk('local')->files('id-card-signatures'));
        $this->assertCount(1, Storage::disk('local')->files('id-card-seals'));
        $this->getJson($this->url('id-card-settings/signature'))->assertOk();
        $this->getJson($this->url('id-card-settings/seal'))->assertOk();

        $card = $this->issueCard($this->employeeWithPhoto());

        $this->assertSame('/api/hr/id-cards/'.$card['id'].'/signature', $card['signature_url']);
        $this->assertSame('/api/hr/id-cards/'.$card['id'].'/seal', $card['seal_url']);
        $this->getJson($this->url('id-cards/'.$card['id'].'/signature'))->assertOk();
        $this->getJson($this->url('id-cards/'.$card['id'].'/seal'))->assertOk();
    }

    public function test_replace_and_remove_never_delete_files_and_cards_keep_old_signature(): void
    {
        $this->asAdmin($this->rootA);
        $this->upload(['signature' => UploadedFile::fake()->image('a.png'), 'seal' => UploadedFile::fake()->image('s.png')])->assertOk();
        $oldSignature = Storage::disk('local')->files('id-card-signatures')[0];
        $card = $this->issueCard($this->employeeWithPhoto());

        $this->upload(['signature' => UploadedFile::fake()->image('b.png')])->assertOk();
        $this->assertCount(2, Storage::disk('local')->files('id-card-signatures'));
        $this->assertSame($oldSignature, IdCard::query()->find($card['id'])->snap_signature_path);
        $this->getJson($this->url('id-cards/'.$card['id'].'/signature'))->assertOk();

        $this->postJson($this->url('id-card-settings'), ['remove_signature' => 1, 'remove_seal' => 1])->assertOk()
            ->assertJsonPath('settings.signature_url', null)
            ->assertJsonPath('settings.seal_url', null);
        $this->assertCount(2, Storage::disk('local')->files('id-card-signatures'));
        $this->assertCount(1, Storage::disk('local')->files('id-card-seals'));
        $this->assertNull(IdCardSetting::query()->where('hokimlik_id', $this->rootA->id)->first()->signature_path);
        $this->getJson($this->url('id-card-settings/signature'))->assertNotFound();
        $this->getJson($this->url('id-card-settings/seal'))->assertNotFound();
        $this->getJson($this->url('id-cards/'.$card['id'].'/seal'))->assertOk();
    }

    public function test_card_signature_404_when_none_and_other_tenant_card_is_hidden(): void
    {
        $this->asAdmin($this->rootA);
        $mine = $this->issueCard($this->employeeWithPhoto());
        $other = $this->insertCard($this->employeeWithPhoto($this->rootB), [
            'snap_signature_path' => 'id-card-signatures/b.png', 'snap_seal_path' => 'id-card-seals/b.png',
        ]);
        Storage::disk('local')->put('id-card-signatures/b.png', 'x');
        Storage::disk('local')->put('id-card-seals/b.png', 'x');

        $this->getJson($this->url('id-cards/'.$mine['id'].'/signature'))->assertNotFound();
        $this->getJson($this->url('id-cards/'.$mine['id'].'/seal'))->assertNotFound();

        $this->withTenantScopeActive(function () use ($other) {
            $this->getJson($this->url('id-cards/'.$other->id.'/signature'))->assertNotFound();
            $this->getJson($this->url('id-cards/'.$other->id.'/seal'))->assertNotFound();
        });
    }

    public function test_signature_routes_require_auth(): void
    {
        $card = $this->insertCard($this->employeeWithPhoto());

        $this->getJson($this->url('id-cards/'.$card->id.'/signature'))->assertUnauthorized();
        $this->getJson($this->url('id-card-settings/seal'))->assertUnauthorized();
    }

    public function test_verify_returns_latin_snapshot_values(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->issueCard($this->employeeWithPhoto());
        $token = IdCard::query()->find($card['id'])->verify_token;

        $this->getJson('/api/public/id-cards/verify/'.$token)->assertOk()
            ->assertJsonPath('full_name', 'Sinovov Test Eduardovich')
            ->assertJsonPath('position', 'bosh mutaxassis');
    }

    public function test_list_items_carry_v12_fields(): void
    {
        $this->asAdmin($this->rootA);
        $this->issueCard($this->employeeWithPhoto());

        $this->getJson($this->url('id-cards'))->assertOk()->assertJsonStructure(['cards' => ['data' => [[
            'snap_last_name_lat', 'snap_first_name_lat', 'snap_middle_name_lat', 'snap_position_lat',
            'snap_department_lat', 'snap_organization_lat', 'address', 'phone', 'website', 'signature_url', 'seal_url',
        ]]]]);
    }
}
