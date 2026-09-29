<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Console\RunPipelineCommand;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

class RunPipelineCommandTest extends OutreachTestCase
{
    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        config(['outreach.pipeline.ai_node_url' => 'http://node.test']);
    }

    public function test_it_does_nothing_while_disabled(): void
    {
        config(['outreach.pipeline.enabled' => false]);
        $lead = $this->company($this->viloyat(), ['stage' => Stage::FOUND]);
        $this->contact($lead);

        $this->artisan('outreach:pipeline')->expectsOutputToContain('Pipeline is off')->assertSuccessful();
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
    }

    public function test_a_down_node_still_verifies_and_records_the_outage(): void
    {
        config(['outreach.pipeline.enabled' => true]);
        $lead = $this->company($this->viloyat(), ['stage' => Stage::FOUND, 'tier' => 'A', 'domain' => 'down-'.uniqid().'.test']);
        $this->contact($lead);
        Http::fake([
            'https://'.$lead->domain.'/' => Http::response('<html><body><p>'.str_repeat('Acme builds apps for banks. ', 10).'</p></body></html>', 200, ['Content-Type' => 'text/html']),
            'node.test/*' => Http::failedConnection('refused'),
        ]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        $this->artisan('outreach:pipeline')->expectsOutputToContain('AI-node unavailable')->assertSuccessful();

        $this->assertSame(Stage::VERIFIED, $lead->fresh()->stage);
        $this->assertFalse(app(PipelineHealth::class)->get()['ok']);
        $this->assertNull($lead->fresh()->facts);
        $this->assertSame('node_down', app(PipelineHealth::class)->run()['outcome']);
        // The run lock is released even though the run stopped early.
        $this->assertTrue(Cache::lock('outreach:pipeline', 1)->get());
    }

    public function test_it_does_nothing_while_another_run_holds_the_lock(): void
    {
        config(['outreach.pipeline.enabled' => true]);
        $lead = $this->company($this->viloyat(), ['stage' => Stage::FOUND]);
        $this->contact($lead);
        Http::fake();
        $this->travelTo(Carbon::create(2026, 10, 1, 4, 30, 0, 'UTC'));
        $this->assertTrue(Cache::lock('outreach:pipeline', 60)->get());

        $this->artisan('outreach:pipeline')->expectsOutputToContain('Another pipeline run is in progress.')->assertSuccessful();

        $this->assertSame('2026-10-01T04:30:00+00:00', app(PipelineHealth::class)->run()['skipped_at']);

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        Http::assertNothingSent();
    }

    public function test_a_run_records_when_it_started_and_finished_and_how(): void
    {
        config(['outreach.pipeline.enabled' => true]);
        $this->travelTo(Carbon::create(2026, 10, 1, 4, 30, 0, 'UTC'));
        Http::fake();

        $this->artisan('outreach:pipeline')->assertSuccessful();

        $run = app(PipelineHealth::class)->run();
        $this->assertSame('2026-10-01T04:30:00+00:00', $run['started_at']);
        $this->assertSame('2026-10-01T04:30:00+00:00', $run['finished_at']);
        $this->assertSame('ok', $run['outcome']);
        $this->assertNull($run['sites_unreachable']);
    }

    public function test_the_run_lock_covers_the_longest_realistic_run_only(): void
    {
        // 20 site reads (30 s) with node calls (120 s) plus 20 drafts (120 s) and DNS time: 120 minutes, not 3 hours.
        $this->assertSame(120 * 60, RunPipelineCommand::LOCK_SECONDS);
    }

    public function test_batch_sizes_below_one_still_process_one_lead(): void
    {
        config(['outreach.pipeline.enabled' => true, 'outreach.pipeline.batch' => ['verify' => 0, 'facts' => 0, 'draft' => 0]]);
        $lead = $this->company($this->viloyat(), ['stage' => Stage::FOUND]);
        $this->contact($lead);
        Http::fake();

        $this->artisan('outreach:pipeline')->expectsOutputToContain('verified: 1')->assertSuccessful();

        $this->assertSame(Stage::VERIFIED, $lead->fresh()->stage);
    }
}
