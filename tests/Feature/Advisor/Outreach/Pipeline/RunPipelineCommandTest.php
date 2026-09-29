<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

class RunPipelineCommandTest extends OutreachTestCase
{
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
        $this->app->instance(\App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver::class, new class extends \App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver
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
    }
}
