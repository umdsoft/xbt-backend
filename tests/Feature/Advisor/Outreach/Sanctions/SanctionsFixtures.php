<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * OpenSanctions test data: a targets.simple.csv in the real column layout, a temporary dataset directory and a fake
 * data.opensanctions.org (index.json and the CSV behind the same 307 redirects as the real site). No test reaches
 * the network: Http::preventStrayRequests() is on in every sanctions test.
 */
trait SanctionsFixtures
{
    protected string $sanctionsDir = '';

    /** @var array<string, \Closure> URL => response of the faked data.opensanctions.org */
    private array $served = [];

    private bool $faking = false;

    protected const VERSION = '20261001074701-kru';

    protected const UPDATED_AT = '2026-10-01T07:47:01';

    protected const LATEST = 'https://data.opensanctions.org/datasets/latest/sanctions/';

    protected const ARTIFACTS = 'https://data.opensanctions.org/artifacts/sanctions/';

    private const COLUMNS = [
        'id', 'schema', 'name', 'aliases', 'birth_date', 'countries', 'addresses', 'identifiers', 'sanctions', 'phones',
        'emails', 'program_ids', 'dataset', 'first_seen', 'last_seen', 'last_change',
    ];

    protected function useSanctionsDir(): void
    {
        $this->sanctionsDir = storage_path('framework/testing/sanctions-'.bin2hex(random_bytes(6)));
        config([
            'outreach.sanctions.path' => $this->sanctionsDir,
            'outreach.sanctions.enabled' => true,
            'outreach.sanctions.url' => self::LATEST.'targets.simple.csv',
        ]);
        Http::preventStrayRequests();
    }

    protected function dropSanctionsDir(): void
    {
        if ($this->sanctionsDir !== '' && is_dir($this->sanctionsDir)) {
            File::deleteDirectory($this->sanctionsDir);
        }
    }

    /**
     * @param  list<array{id: string, name: string, schema?: string, aliases?: list<string>, countries?: string, dataset?: string}>  $rows
     */
    protected function sanctionsCsv(array $rows): string
    {
        $out = fopen('php://temp', 'w+b');
        fputcsv($out, self::COLUMNS, ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'], $r['schema'] ?? 'Company', $r['name'], implode(';', $r['aliases'] ?? []), '', $r['countries'] ?? 'ru',
                '', '', '', '', '', '', $r['dataset'] ?? 'US OFAC Specially Designated Nationals (SDN) List;EU Sanctions Map',
                '2025-01-01T00:00:00', '2026-10-01T07:00:00', '2026-09-01T00:00:00',
            ], ',', '"', '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * Fakes data.opensanctions.org serving one dataset version: latest/index.json and latest/targets.simple.csv
     * answer 307 to the versioned artifacts, as the real site does. Called again, the site serves the new version
     * (one fake, registered once: Laravel keeps the first matching stub). Each request gets a fresh response, since
     * the downloader reads and closes every body as with a real server.
     *
     * @param  array<string, mixed>  $resource  overrides of the targets.simple.csv resource entry in index.json
     * @param  array<string, mixed>  $meta  overrides of index.json's top-level fields (null removes one)
     */
    protected function fakeOpenSanctions(string $csv, string $version = self::VERSION, string $updatedAt = self::UPDATED_AT, array $resource = [], array $meta = []): void
    {
        $base = self::ARTIFACTS.$version.'/';
        $index = array_filter(array_merge([
            'name' => 'sanctions', 'updated_at' => $updatedAt, 'version' => $version, 'type' => 'collection',
            'target_count' => max(0, substr_count(rtrim($csv, "\n"), "\n")), // one row per line in these fixtures
            'resources' => [array_filter(array_merge([
                'name' => 'targets.simple.csv', 'checksum' => sha1($csv), 'size' => strlen($csv),
                'mime_type' => 'text/csv', 'path' => 'targets.simple.csv', 'url' => $base.'targets.simple.csv',
            ], $resource), fn ($v) => $v !== null)],
        ], $meta), fn ($v) => $v !== null);
        $this->served = [
            self::LATEST.'index.json' => fn () => Http::response('', 307, ['Location' => $base.'index.json']),
            $base.'index.json' => fn () => Http::response($index, 200),
            self::LATEST.'targets.simple.csv' => fn () => Http::response('', 307, ['Location' => $base.'targets.simple.csv']),
            $base.'targets.simple.csv' => fn () => Http::response($csv, 200, ['Content-Type' => 'text/csv']),
        ];
        if (! $this->faking) {
            $this->faking = true;
            // Other URLs fall through to later fakes (or to preventStrayRequests).
            Http::fake(fn (Request $request) => isset($this->served[$request->url()]) ? ($this->served[$request->url()])() : null);
        }
    }

    /** @return list<array{id: string, name: string, schema?: string, aliases?: list<string>, countries?: string, dataset?: string}> */
    protected function sanctionedRows(): array
    {
        return [
            ['id' => 'NK-roso', 'name' => 'Rosoboronexport', 'aliases' => ['JSC Rosoboronexport', 'Рособоронэкспорт']],
            ['id' => 'NK-sigma', 'name' => 'Federal State Unitary Enterprise Sigma Plant', 'aliases' => ['Sigmatek Holding Ltd'], 'countries' => 'ru;by'],
            ['id' => 'NK-global', 'name' => 'Global Industries', 'schema' => 'Organization'],
            ['id' => 'NK-romashka', 'name' => 'Romashka LLC', 'schema' => 'LegalEntity'],
            ['id' => 'NK-rostec', 'name' => 'State Corporation Rostec', 'aliases' => ['Ростех']],
            ['id' => 'NK-almaz', 'name' => 'Almaz-Antey', 'schema' => 'Organization'],
            ['id' => 'NK-nova4', 'name' => 'Nova Petroleum Shipping Refining Company'],
            ['id' => 'NK-person', 'name' => 'Ivan Sidorov', 'schema' => 'Person', 'aliases' => ['Sidorov']],
            ['id' => 'NK-vessel', 'name' => 'ABRAU', 'schema' => 'Vessel'],
            ['id' => 'NK-abc', 'name' => 'ABC', 'schema' => 'Company'],
        ];
    }

    /**
     * Listings as the real index spells them (review 2026-10-01, C1–C3): short aliases, ASCII Turkish names,
     * spelled-out legal forms, 2–3 letter acronyms.
     *
     * @return list<array{id: string, name: string, schema?: string, aliases?: list<string>, countries?: string, dataset?: string}>
     */
    protected function realStyleRows(): array
    {
        return [
            ['id' => 'NK-hik', 'name' => 'Hangzhou Hikvision Digital Technology Co., Ltd.', 'aliases' => ['Hikvision'], 'countries' => 'cn'],
            ['id' => 'NK-kasp', 'name' => 'KASPERSKY', 'aliases' => ['Kaspersky Lab']],
            ['id' => 'NK-kalash', 'name' => 'JSC Kalashnikov Concern', 'aliases' => ['Kalashnikov', 'Concern Kalashnikov']],
            ['id' => 'NK-ozkaya', 'name' => 'OZKAYA OTOMOTIV MAMULLERI PAZARLAMA SANAYI VE TICARET ANONIM SIRKETI', 'aliases' => ['OZKAYA OTOMOTIV'], 'countries' => 'tr'],
            ['id' => 'NK-ucar', 'name' => 'Own Ucar Gida Insaat Sanayi ve Ticaret Limited Sirketi', 'countries' => 'tr'],
            ['id' => 'NK-atadoruk', 'name' => 'Atadoruk Havacilik Savunma Sanayi Ticaret Limited Sirketi', 'aliases' => ['Atadoruk Aviation'], 'countries' => 'tr'],
            ['id' => 'NK-sinerji', 'name' => 'SINERJI ENDUSTRIYEL EKIPMAN VE INSAAT MALZEMELERI DIS TICARET LIMITED SIRKETI', 'countries' => 'tr'],
            ['id' => 'NK-demirci', 'name' => 'DEMIRCI BILISIM TICARET SANAYI LIMITED SIRKETI', 'countries' => 'tr'],
            ['id' => 'NK-vtb', 'name' => 'VTB Bank', 'aliases' => ['VTB']],
            ['id' => 'NK-gaz', 'name' => 'Gaz Group', 'aliases' => ['Gaz PAO']],
            ['id' => 'NK-mts', 'name' => 'Публічне акціонерне товариство "Мобільні телесистеми"', 'aliases' => ['MTS']],
            ['id' => 'NK-tmtech', 'name' => 'LIMITED LIABILITY COMPANY TM TECH'],
            ['id' => 'NK-7tv', 'name' => 'LIMITED LIABILITY COMPANY 7TV MEDIA GROUP', 'aliases' => ['7TV MEDIA GRUPPA']],
            ['id' => 'NK-eds', 'name' => 'JSC Emergency Digital Solutions (EDS)', 'aliases' => ['EDS', 'Joint Stock Company Emergency Digital Solutions']],
            ['id' => 'NK-rsb', 'name' => 'RSB Group', 'aliases' => ['RSB Grupp']],
            ['id' => 'NK-sd', 'name' => 'S&D SOLUTIONS LIMITED LIABILITY COMPANY'],
        ];
    }
}
