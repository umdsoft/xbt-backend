<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use App\Domains\Advisor\Outreach\Mcp\OutreachServer;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsIndex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server\Attributes\Instructions;
use ReflectionClass;
use Tests\TestCase;

/**
 * The daily download of the OpenSanctions "sanctions" collection (outreach:sanctions-refresh, 03:00 Asia/Tashkent):
 * https on data.opensanctions.org only, redirects only within that host, size cap, checksum, once per dataset
 * version and at most once a day; temp file then rename, so a failed download never replaces a good dataset.
 */
class SanctionsRefreshTest extends TestCase
{
    use SanctionsFixtures;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSanctionsDir();
        $this->now = Carbon::create(2026, 10, 1, 22, 0, 0, 'UTC'); // 03:00 in Tashkent
        $this->travelTo($this->now);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $this->dropSanctionsDir();
        parent::tearDown();
    }

    private function dataset(): SanctionsDataset
    {
        return app(SanctionsDataset::class);
    }

    private function csvRequests(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '.csv'))->count();
    }

    public function test_a_refresh_follows_the_redirects_and_builds_the_index(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));

        $result = $this->dataset()->refresh($this->now);

        $this->assertSame('updated', $result['outcome']);
        $state = $this->dataset()->state();
        $this->assertSame(self::VERSION, $state['version']);
        $this->assertSame(self::UPDATED_AT, $state['updated_at']);
        $this->assertSame(8, $state['entities']); // Person and Vessel rows are left out
        $this->assertFileExists($this->sanctionsDir.'/targets.simple.csv');
        $index = SanctionsIndex::load($this->sanctionsDir.'/index.json');
        $this->assertNotNull($index);
        $this->assertSame(self::VERSION, $index->version());
        $this->assertSame([], glob($this->sanctionsDir.'/*.part'));
        $this->assertTrue($this->dataset()->usable($this->now) instanceof SanctionsIndex);
    }

    public function test_the_same_version_is_not_downloaded_again(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));
        $this->dataset()->refresh($this->now);

        $result = $this->dataset()->refresh($this->now->copy()->addDay());

        $this->assertSame('unchanged', $result['outcome']);
        $this->assertSame(1, $this->csvRequests());
    }

    public function test_a_new_version_is_downloaded_at_most_once_a_day(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));
        $this->dataset()->refresh($this->now);
        $newer = $this->sanctionsCsv([...$this->sanctionedRows(), ['id' => 'NK-new', 'name' => 'Newly Listed Corp']]);
        $this->fakeOpenSanctions($newer, '20261002060000-abc', '2026-10-02T06:00:00');

        $this->assertSame('recent', $this->dataset()->refresh($this->now->copy()->addHours(6))['outcome']);
        $this->assertSame(self::VERSION, $this->dataset()->state()['version']);

        $this->assertSame('updated', $this->dataset()->refresh($this->now->copy()->addHours(23))['outcome']);
        $this->assertSame('20261002060000-abc', $this->dataset()->state()['version']);
    }

    public function test_a_redirect_to_another_host_is_refused(): void
    {
        Http::fake([
            self::LATEST.'index.json' => Http::response('', 307, ['Location' => 'https://evil.example/index.json']),
        ]);

        $result = $this->dataset()->refresh($this->now);

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('evil.example', $result['detail']);
        Http::assertSentCount(1);
        $this->assertSame('failed', $this->dataset()->state()['last_refresh']['outcome']);
        $this->assertSame('missing', $this->dataset()->usable($this->now, refreshIfMissing: false));
    }

    public function test_a_csv_url_off_the_host_or_without_https_is_never_requested(): void
    {
        $csv = $this->sanctionsCsv($this->sanctionedRows());
        $this->fakeOpenSanctions($csv, resource: ['url' => 'http://data.opensanctions.org/artifacts/sanctions/x/targets.simple.csv']);

        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);
        $this->assertSame(0, $this->csvRequests());

        config(['outreach.sanctions.url' => 'http://data.opensanctions.org/datasets/latest/sanctions/targets.simple.csv']);
        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);
    }

    public function test_a_checksum_mismatch_keeps_the_previous_dataset(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));
        $this->dataset()->refresh($this->now);
        $newer = $this->sanctionsCsv([['id' => 'NK-new', 'name' => 'Newly Listed Corp']]);
        $this->fakeOpenSanctions($newer, '20261002060000-abc', '2026-10-02T06:00:00', ['checksum' => str_repeat('0', 40)]);

        $result = $this->dataset()->refresh($this->now->copy()->addDay());

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('checksum', $result['detail']);
        $this->assertSame(self::VERSION, $this->dataset()->state()['version']);
        $this->assertSame(self::VERSION, SanctionsIndex::load($this->sanctionsDir.'/index.json')?->version());
        $this->assertSame([], glob($this->sanctionsDir.'/*.part'));
    }

    public function test_a_dataset_over_the_size_cap_is_refused(): void
    {
        $csv = $this->sanctionsCsv($this->sanctionedRows());
        config(['outreach.sanctions.max_bytes' => strlen($csv) - 1]);

        // declared too large: nothing is downloaded
        $this->fakeOpenSanctions($csv);
        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);
        $this->assertSame(0, $this->csvRequests());

        // declared small, body too large: the download stops
        $this->fakeOpenSanctions($csv, resource: ['size' => 10]);
        $result = $this->dataset()->refresh($this->now);
        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('bytes', $result['detail']);
        $this->assertSame([], glob($this->sanctionsDir.'/*.part'));
        $this->assertFileDoesNotExist($this->sanctionsDir.'/index.json');
        $this->assertFileDoesNotExist($this->sanctionsDir.'/targets.simple.csv');
    }

    /** Review I1: a file that cannot be verified is never used. */
    public function test_a_missing_or_unverifiable_checksum_is_refused_before_downloading(): void
    {
        $csv = $this->sanctionsCsv($this->sanctionedRows());

        $this->fakeOpenSanctions($csv, resource: ['checksum' => null]);
        $result = $this->dataset()->refresh($this->now);
        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('checksum', $result['detail']);

        $this->fakeOpenSanctions($csv, resource: ['checksum' => 'md5:abc']);
        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);

        $this->assertSame(0, $this->csvRequests());
        $this->assertFileDoesNotExist($this->sanctionsDir.'/index.json');
    }

    public function test_a_sha256_checksum_is_verified_too(): void
    {
        $csv = $this->sanctionsCsv($this->sanctionedRows());
        $this->fakeOpenSanctions($csv, resource: ['checksum' => hash('sha256', $csv)]);

        $this->assertSame('updated', $this->dataset()->refresh($this->now)['outcome']);
    }

    public function test_bytes_must_equal_the_declared_size(): void
    {
        $csv = $this->sanctionsCsv($this->sanctionedRows());

        $this->fakeOpenSanctions($csv, resource: ['size' => strlen($csv) + 5]);
        $result = $this->dataset()->refresh($this->now);
        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('declared', $result['detail']);

        $this->fakeOpenSanctions($csv, resource: ['size' => null]);
        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);
        $this->assertFileDoesNotExist($this->sanctionsDir.'/index.json');
    }

    public function test_the_parsed_rows_must_match_the_target_count(): void
    {
        $csv = $this->sanctionsCsv($this->sanctionedRows()); // 10 rows, 8 of them companies or organisations

        $this->fakeOpenSanctions($csv, meta: ['target_count' => 50]);
        $result = $this->dataset()->refresh($this->now);
        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('target_count', $result['detail']);

        $this->fakeOpenSanctions($csv, meta: ['target_count' => null]);
        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);
        $this->assertFileDoesNotExist($this->sanctionsDir.'/index.json');
    }

    public function test_a_file_with_too_few_companies_for_its_targets_is_refused(): void
    {
        // A schema renamed in the export would leave almost only persons: 1 company in 10 targets.
        $rows = [['id' => 'NK-c', 'name' => 'Only Company']];
        foreach (range(1, 9) as $i) {
            $rows[] = ['id' => "NK-p{$i}", 'name' => "Person {$i}", 'schema' => 'Person'];
        }
        $this->fakeOpenSanctions($this->sanctionsCsv($rows));

        $result = $this->dataset()->refresh($this->now);

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('companies', $result['detail']);
    }

    public function test_a_new_index_more_than_ten_percent_smaller_is_refused_and_the_previous_one_kept(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv([...$this->sanctionedRows(), ...$this->realStyleRows()])); // 24 kept
        $this->dataset()->refresh($this->now);
        $smaller = $this->sanctionsCsv($this->realStyleRows()); // 16 kept: a third fewer
        $this->fakeOpenSanctions($smaller, '20261002060000-abc', '2026-10-02T06:00:00');

        $result = $this->dataset()->refresh($this->now->copy()->addDay());

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('10%', $result['detail']);
        $this->assertSame(self::VERSION, $this->dataset()->state()['version']);
        $this->assertSame(self::VERSION, SanctionsIndex::load($this->sanctionsDir.'/index.json')?->version());
        $this->assertTrue($this->dataset()->usable($this->now->copy()->addDay()) instanceof SanctionsIndex);

        // A person who checked the drop accepts it once.
        $this->travelTo($this->now->copy()->addDay());
        $this->artisan('outreach:sanctions-refresh', ['--accept-drop' => true])->expectsOutputToContain('updated')->assertSuccessful();
        $this->assertSame('20261002060000-abc', $this->dataset()->state()['version']);
    }

    public function test_an_unreadable_index_of_the_current_version_is_rebuilt_from_the_held_csv(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));
        $this->dataset()->refresh($this->now);
        file_put_contents($this->sanctionsDir.'/index.json', '{broken');

        $result = $this->dataset()->refresh($this->now->copy()->addHour());

        $this->assertSame('rebuilt', $result['outcome']);
        $this->assertSame(1, $this->csvRequests()); // no second download
        $this->assertNotNull(SanctionsIndex::load($this->sanctionsDir.'/index.json'));
    }

    public function test_a_file_without_the_expected_columns_is_refused(): void
    {
        $this->fakeOpenSanctions("id,caption\nNK-1,Something\n");

        $result = $this->dataset()->refresh($this->now);

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('column', $result['detail']);
    }

    public function test_an_index_json_without_a_date_is_refused(): void
    {
        Http::fake([
            self::LATEST.'index.json' => Http::response(['name' => 'sanctions'], 200),
        ]);

        $this->assertSame('failed', $this->dataset()->refresh($this->now)['outcome']);
    }

    public function test_the_command_refreshes_and_reports(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));

        $this->artisan('outreach:sanctions-refresh')->expectsOutputToContain('updated')->assertSuccessful();

        $this->assertSame(self::VERSION, $this->dataset()->state()['version']);
    }

    public function test_the_command_does_nothing_while_disabled(): void
    {
        config(['outreach.sanctions.enabled' => false]);
        Http::fake();

        $this->artisan('outreach:sanctions-refresh')->expectsOutputToContain('off')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_refresh_is_scheduled_daily_at_three_in_tashkent(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'outreach:sanctions-refresh'));

        $this->assertNotNull($event);
        $this->assertSame('0 3 * * *', $event->expression);
        $this->assertSame('Asia/Tashkent', $event->timezone);
    }

    public function test_the_mcp_instructions_say_the_server_screens_sanctions_itself(): void
    {
        $instructions = (new ReflectionClass(OutreachServer::class))->getAttributes(Instructions::class)[0]->newInstance()->value;

        $this->assertStringContainsString('the server screens verified companies by itself', $instructions);
        $this->assertStringContainsString('call mark_sanctions only with the user\'s explicit decision', $instructions);
        $this->assertStringContainsString('show the candidates from get_company', $instructions);
        $this->assertStringNotContainsString('Mail loop: mark_sanctions', $instructions);
    }

    public function test_the_defaults(): void
    {
        $this->assertSame(500, config('outreach.sanctions.batch'));
        $this->assertSame(3, config('outreach.sanctions.max_age_days'));
        $this->assertSame('https://data.opensanctions.org/datasets/latest/sanctions/targets.simple.csv', SanctionsDataset::DEFAULT_URL);
    }
}
