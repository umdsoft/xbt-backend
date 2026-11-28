<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Services\IdCards\UzLatinTransliterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class IdCardSettingsTest extends IdCardTestCase
{
    public function test_get_returns_defaults_without_creating_row(): void
    {
        $this->asAdmin($this->rootA);

        $this->getJson($this->url('id-card-settings'))->assertOk()->assertExactJson(['settings' => [
            'organization_title' => UzLatinTransliterator::transliterate($this->rootA->name_cyr),
            'signer_title' => 'HOKIM',
            'signer_name' => '',
            'validity_years' => 3,
            'logo_url' => null,
            'card_number_prefix' => 'XVH',
            'address' => 'Xorazm viloyati, Urganch shahri, H.Olimjon ko‘chasi, 1-uy',
            'phone' => '+998 62 222 11 11',
            'website' => 'www.xorazm.uz',
            'signature_url' => null,
            'seal_url' => null,
        ]]);
        $this->assertDatabaseMissing('id_card_settings', ['hokimlik_id' => $this->rootA->id], 'hr');
    }

    public function test_update_persists_fields_and_keeps_single_row_per_tenant(): void
    {
        $this->asAdmin($this->rootA);
        $payload = ['organization_title' => 'Ташкилот', 'signer_title' => 'Раис', 'signer_name' => 'А. Каримов', 'validity_years' => 4];

        $this->postJson($this->url('id-card-settings'), $payload)->assertOk()->assertJsonPath('settings.signer_name', 'А. Каримов');
        $this->putJson($this->url('id-card-settings'), ['validity_years' => 5] + $payload)->assertOk();

        $this->assertSame(1, DB::connection('hr')->table('id_card_settings')->where('hokimlik_id', $this->rootA->id)->count());
        $this->getJson($this->url('id-card-settings'))->assertJsonPath('settings.validity_years', 5);
    }

    public function test_update_validates_input(): void
    {
        $this->asAdmin($this->rootA);

        $this->postJson($this->url('id-card-settings'), ['validity_years' => 99])->assertStatus(422)->assertJsonValidationErrors('validity_years');
        $this->postJson($this->url('id-card-settings'), ['logo' => UploadedFile::fake()->create('x.exe', 10, 'application/octet-stream')])
            ->assertStatus(422)->assertJsonValidationErrors('logo');
        $this->postJson($this->url('id-card-settings'), ['logo' => UploadedFile::fake()->image('big.png')->size(2048)])
            ->assertStatus(422)->assertJsonValidationErrors('logo');
    }

    public function test_logo_upload_serve_replace_and_remove(): void
    {
        $this->asAdmin($this->rootA);

        $r = $this->post($this->url('id-card-settings'), ['_method' => 'PUT', 'logo' => UploadedFile::fake()->image('gerb.png', 100, 100)], ['Accept' => 'application/json']);
        $r->assertOk()->assertJsonPath('settings.logo_url', '/api/hr/id-card-settings/logo');

        $files = Storage::disk('local')->files('id-card-logos');
        $this->assertCount(1, $files);
        $this->getJson($this->url('id-card-settings/logo'))->assertOk();

        $this->post($this->url('id-card-settings'), ['logo' => UploadedFile::fake()->image('new.jpg')], ['Accept' => 'application/json'])->assertOk();
        $newFiles = Storage::disk('local')->files('id-card-logos');
        $this->assertCount(1, $newFiles);
        $this->assertNotSame($files[0], $newFiles[0]);

        $this->postJson($this->url('id-card-settings'), ['remove_logo' => 1])->assertOk()->assertJsonPath('settings.logo_url', null);
        $this->assertSame([], Storage::disk('local')->files('id-card-logos'));
        $this->getJson($this->url('id-card-settings/logo'))->assertNotFound();
    }

    public function test_settings_require_tenant_in_global_mode(): void
    {
        $this->asAdmin(null);

        $this->getJson($this->url('id-card-settings'))->assertStatus(422)->assertJsonValidationErrors('tenant');
    }
}
