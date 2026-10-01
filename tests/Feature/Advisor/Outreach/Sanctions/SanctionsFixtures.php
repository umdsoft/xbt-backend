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
     */
    protected function fakeOpenSanctions(string $csv, string $version = self::VERSION, string $updatedAt = self::UPDATED_AT, array $resource = []): void
    {
        $base = self::ARTIFACTS.$version.'/';
        $index = [
            'name' => 'sanctions', 'updated_at' => $updatedAt, 'version' => $version, 'type' => 'collection',
            'resources' => [array_merge([
                'name' => 'targets.simple.csv', 'checksum' => sha1($csv), 'size' => strlen($csv),
                'mime_type' => 'text/csv', 'path' => 'targets.simple.csv', 'url' => $base.'targets.simple.csv',
            ], $resource)],
        ];
        $this->served = [
            self::LATEST.'index.json' => fn () => Http::response('', 307, ['Location' => $base.'index.json']),
            $base.'index.json' => fn () => Http::response($index, 200),
            self::LATEST.'targets.simple.csv' => fn () => Http::response('', 307, ['Location' => $base.'targets.simple.csv']),
            $base.'targets.simple.csv' => fn () => Http::response($csv, 200, ['Content-Type' => 'text/csv']),
        ];
        if (! $this->faking) {
            $this->faking = true;
            Http::fake(fn (Request $request) => isset($this->served[$request->url()])
                ? ($this->served[$request->url()])()
                : Http::response('not found', 404));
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
}
