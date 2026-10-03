<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineRequest;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** «Хат тайёрлаш» on the Kanban column «Текширилди» (owner decision 2026-10-03). */
class PipelineRequestTest extends OutreachTestCase
{
    private const RUN = '/api/advisor/outreach/sending/pipeline/run';

    protected function setUp(): void
    {
        parent::setUp();
        // The dev DB is shared: park every existing lead so only this test's leads are in the queues.
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        config(['outreach.pipeline.ai_node_url' => 'http://node.test', 'outreach.pipeline.enabled' => true]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_only_approvers_can_ask(): void
    {
        $this->actingAs($this->tuman(), 'sanctum')->postJson(self::RUN)->assertForbidden();
        $this->assertNull(app(PipelineRequest::class)->current());
    }

    public function test_the_button_opens_one_request_and_pressing_again_starts_nothing_twice(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 3, 9, 0, 0, 'UTC'));
        $api = $this->actingAs($this->viloyat(), 'sanctum');

        $api->postJson(self::RUN)->assertOk()
            ->assertJsonPath('request.open.requested_at', '2026-10-03T09:00:00+00:00')
            ->assertJsonPath('request.open.drafted', 0)
            ->assertJsonStructure(['queue' => ['to_facts', 'to_draft', 'waiting_sanctions', 'waiting_template']]);

        $this->travelTo(Carbon::create(2026, 10, 3, 9, 0, 30, 'UTC'));
        $api->postJson(self::RUN)->assertOk()->assertJsonPath('request.open.requested_at', '2026-10-03T09:00:00+00:00');
        $this->assertSame(1, AuditEntry::query()->where('action', 'pipeline.requested')->where('created_at', '>=', now()->subMinute())->count());
    }

    public function test_it_is_refused_while_the_pipeline_is_off(): void
    {
        config(['outreach.pipeline.enabled' => false]);

        $this->actingAs($this->viloyat(), 'sanctum')->postJson(self::RUN)
            ->assertStatus(422)->assertJsonPath('reason', 'pipeline_off');
        $this->assertNull(app(PipelineRequest::class)->current());
    }

    public function test_the_every_minute_entry_is_silent_when_nobody_asked(): void
    {
        $lead = $this->company($this->viloyat(), ['stage' => Stage::FOUND]);
        $this->contact($lead);
        Http::fake();

        $this->artisan('outreach:pipeline --requested')->doesntExpectOutputToContain('verified:')->assertSuccessful();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        $this->assertNull(app(PipelineHealth::class)->run()['started_at'] ?? null);
        Http::assertNothingSent();
    }

    public function test_a_request_with_nothing_left_to_draft_closes_as_done(): void
    {
        $requests = app(PipelineRequest::class);
        $requests->open(Actor::ui($this->viloyat()), Carbon::now());

        $this->artisan('outreach:pipeline --requested')->expectsOutputToContain('request: done')->assertSuccessful();

        $this->assertNull($requests->current());
        $this->assertSame(PipelineRequest::DONE, $requests->last()['reason']);
        $this->assertSame(1, $requests->last()['runs']);
        $this->assertSame(0, $requests->last()['remaining']['to_draft']);
    }

    public function test_a_down_node_closes_the_request_and_says_so(): void
    {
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
        $requests = app(PipelineRequest::class);
        $requests->open(Actor::ui($this->viloyat()), Carbon::now());

        $this->artisan('outreach:pipeline --requested')->expectsOutputToContain('request: node_down')->assertSuccessful();

        $this->assertSame(Stage::VERIFIED, $lead->fresh()->stage); // the run itself went as far as the node allowed
        $this->assertNull($requests->current());
        $this->assertSame(PipelineRequest::NODE_DOWN, $requests->last()['reason']);
        $this->assertGreaterThanOrEqual(1, $requests->last()['remaining']['to_facts']);
    }

    public function test_a_request_closes_when_the_pipeline_was_switched_off_meanwhile(): void
    {
        $requests = app(PipelineRequest::class);
        $requests->open(Actor::ui($this->viloyat()), Carbon::now());
        config(['outreach.pipeline.enabled' => false]);

        $this->artisan('outreach:pipeline --requested')->expectsOutputToContain('Pipeline is off')->assertSuccessful();

        $this->assertNull($requests->current());
        $this->assertSame(PipelineRequest::DISABLED, $requests->last()['reason']);
    }

    public function test_the_ordinary_run_leaves_an_open_request_alone(): void
    {
        $requests = app(PipelineRequest::class);
        $requests->open(Actor::ui($this->viloyat()), Carbon::now());

        $this->artisan('outreach:pipeline')->assertSuccessful();

        $this->assertNotNull($requests->current()); // the every-minute entry settles it
    }
}
