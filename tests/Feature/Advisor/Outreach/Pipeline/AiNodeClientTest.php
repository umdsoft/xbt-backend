<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeClient;
use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

class AiNodeClientTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['outreach.pipeline.ai_node_url' => 'http://node.test', 'outreach.pipeline.ai_node_token' => 'secret']);
    }

    public function test_facts_and_hook_follow_the_contract_and_record_health(): void
    {
        Http::fake([
            'node.test/outreach/facts' => Http::response(['what_they_do' => ' Acme builds apps. ', 'facts' => ['Offices in Riga.', ''], 'enough' => true, 'model' => 'qwen3.6:latest']),
            'node.test/outreach/hook' => Http::response(['ok' => false, 'sentence' => 'x', 'problems' => ['length:1']]),
        ]);
        $node = app(AiNodeClient::class);

        $facts = $node->facts('Acme', 'acme.test', 'site text');
        $this->assertSame(['what_they_do' => 'Acme builds apps.', 'facts' => ['Offices in Riga.'], 'enough' => true, 'model' => 'qwen3.6:latest'], $facts);

        $hook = $node->hook('Acme', 'en', $facts, 'Riga');
        $this->assertSame(['ok' => false, 'sentence' => 'x', 'problems' => ['length:1']], $hook);

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-AI-Token', 'secret')
            && $r->url() === 'http://node.test/outreach/hook' && $r['language'] === 'en' && $r['city'] === 'Riga' && $r['facts'] === ['Offices in Riga.']);
        $this->assertTrue(app(PipelineHealth::class)->get()['ok']);
    }

    public function test_a_down_node_throws_and_is_recorded(): void
    {
        Http::fake(['node.test/*' => Http::failedConnection('Connection refused')]);

        try {
            app(AiNodeClient::class)->facts('Acme', 'acme.test', 'x');
            $this->fail('expected AiNodeUnavailable');
        } catch (AiNodeUnavailable $e) {
            $this->assertStringContainsString('Connection refused', $e->getMessage());
        }
        $health = app(PipelineHealth::class)->get();
        $this->assertFalse($health['ok']);
        $this->assertStringContainsString('Connection refused', $health['error']);
    }

    public function test_an_error_status_is_unavailable(): void
    {
        Http::fake(['node.test/*' => Http::response(['detail' => 'ollama: down'], 503)]);

        $this->expectException(AiNodeUnavailable::class);
        app(AiNodeClient::class)->hook('Acme', 'en', [], null);
    }
}
