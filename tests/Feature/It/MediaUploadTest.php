<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Filament\Resources\MediaAssets\Pages\CreateMediaAsset;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\ItAccess;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/** Media library: uploads to it_public with dimensions; licence data mandatory. */
final class MediaUploadTest extends ItTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(MediaAsset::DISK_UPLOAD);
        Filament::setCurrentPanel(Filament::getPanel('it'));

        $editor = $this->makeUser(ItAccess::EDITOR);
        $editor->saveAppAuthenticationSecret(app(Google2FA::class)->generateSecretKey(16));
        $this->actingAs($editor->fresh(), 'it_admin');
    }

    public function test_upload_stores_file_and_dimensions(): void
    {
        Livewire::test(CreateMediaAsset::class)
            ->fillForm([
                'path' => UploadedFile::fake()->image('khiva.jpg', 1200, 800),
                'key' => 't-upload-khiva',
                'alt' => ['en' => 'Khiva', 'ru' => 'Хива', 'uz' => 'Xiva'],
                'author' => 'Jane Photographer',
                'license' => 'CC BY 4.0',
                'license_url' => 'https://creativecommons.org/licenses/by/4.0/',
                'source_url' => 'https://example.com/khiva',
                'status' => ContentStatus::PUBLISHED,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $asset = MediaAsset::query()->where('key', 't-upload-khiva')->firstOrFail();
        $this->assertSame(MediaAsset::DISK_UPLOAD, $asset->disk);
        $this->assertStringStartsWith('media/', $asset->path);
        Storage::disk(MediaAsset::DISK_UPLOAD)->assertExists($asset->path);
        $this->assertSame(1200, $asset->width);
        $this->assertSame(800, $asset->height);
        $this->assertSame('image/jpeg', $asset->mime);

        $item = collect($this->getJson('/api/it/public/credits')->json('data'))->firstWhere('id', $asset->id);
        $this->assertSame(Storage::disk(MediaAsset::DISK_UPLOAD)->url($asset->path), $item['url']);
        $this->assertStringEndsWith('/storage/it', (string) config('filesystems.disks.it_public.url'));
        $this->assertSame(storage_path('app/public/it'), config('filesystems.disks.it_public.root'));
        $this->assertSame(1200, $item['width']);
    }

    public function test_svg_is_rejected(): void
    {
        Livewire::test(CreateMediaAsset::class)
            ->fillForm([
                'path' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
                'alt' => ['en' => 'x'],
                'author' => 'A',
                'license' => 'client',
            ])
            ->call('create')
            ->assertHasFormErrors(['path']);
    }

    public function test_licence_urls_required_unless_client(): void
    {
        Livewire::test(CreateMediaAsset::class)
            ->fillForm([
                'path' => UploadedFile::fake()->image('a.png', 10, 10),
                'alt' => ['en' => 'a'],
                'author' => 'A',
                'license' => 'CC BY 4.0',
            ])
            ->call('create')
            ->assertHasFormErrors(['license_url', 'source_url']);

        $this->expectException(ValidationException::class);
        MediaAsset::query()->forceCreate(['disk' => MediaAsset::DISK_STATIC, 'path' => 'x', 'author' => 'A', 'license' => 'CC0 1.0']);
    }

    public function test_disk_cannot_be_mass_assigned_or_changed(): void
    {
        $asset = MediaAsset::query()->forceCreate([
            'disk' => MediaAsset::DISK_STATIC, 'path' => 'kalta-minor', 'author' => 'A', 'license' => 'client',
        ]);

        $asset->fill(['disk' => 'local', 'path' => 'kalta-minor-2']);
        $this->assertSame(MediaAsset::DISK_STATIC, $asset->disk, 'disk is not fillable');

        $asset->disk = MediaAsset::DISK_UPLOAD;
        $this->expectException(\DomainException::class);
        $asset->save();
    }
}
