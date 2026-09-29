<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeClient;
use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeRejected;
use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use RuntimeException;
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
            'node.test/outreach/facts' => Http::response(['what_they_do' => ' Acme builds apps. ', 'facts' => ['Offices in Riga.', ''], 'enough' => true, 'brand_name' => ' Acme Soft ', 'model' => 'qwen3.6:latest']),
            'node.test/outreach/hook' => Http::response(['ok' => false, 'sentence' => 'x', 'problems' => ['length:1']]),
        ]);
        $node = app(AiNodeClient::class);

        $facts = $node->facts('Acme', 'acme.test', 'site text');
        $this->assertSame(['what_they_do' => 'Acme builds apps.', 'facts' => ['Offices in Riga.'], 'enough' => true, 'brand_name' => 'Acme Soft', 'model' => 'qwen3.6:latest'], $facts);

        $hook = $node->hook('Acme', 'en', $facts, 'Riga');
        $this->assertSame(['ok' => false, 'sentence' => 'x', 'problems' => ['length:1']], $hook);

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-AI-Token', 'secret')
            && $r->url() === 'http://node.test/outreach/hook' && $r['language'] === 'en' && $r['city'] === 'Riga' && $r['facts'] === ['Offices in Riga.']);
        $this->assertTrue(app(PipelineHealth::class)->get()['ok']);
    }

    public function test_an_older_node_without_a_usable_brand_name_gives_an_empty_one(): void
    {
        Http::fakeSequence('node.test/outreach/facts')
            ->push(['what_they_do' => 'Acme builds apps.', 'facts' => [], 'enough' => true, 'model' => 'm'])
            ->push(['what_they_do' => 'Acme builds apps.', 'facts' => [], 'enough' => true, 'brand_name' => ['Acme'], 'model' => 'm'])
            ->push(['what_they_do' => 'Acme builds apps.', 'facts' => [], 'enough' => true, 'brand_name' => null, 'model' => 'm']);
        $node = app(AiNodeClient::class);

        foreach (range(1, 3) as $ignored) {
            $this->assertSame('', $node->facts('Acme', 'acme.test', 'x')['brand_name']);
        }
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

        try {
            app(AiNodeClient::class)->hook('Acme', 'en', [], null);
            $this->fail('expected AiNodeUnavailable');
        } catch (AiNodeUnavailable $e) {
            $this->assertStringContainsString('HTTP 503', $e->getMessage());
        }
        $health = app(PipelineHealth::class)->get();
        $this->assertFalse($health['ok']);
        $this->assertStringContainsString('HTTP 503', $health['error']);
    }

    public function test_a_refused_request_skips_the_company_and_the_node_stays_ok(): void
    {
        Http::fake(['node.test/*' => Http::response(['detail' => [['type' => 'string_too_long', 'loc' => ['body', 'company']]]], 422)]);

        try {
            app(AiNodeClient::class)->facts('Acme', 'acme.test', 'x');
            $this->fail('expected AiNodeRejected');
        } catch (AiNodeRejected $e) {
            $this->assertStringContainsString('HTTP 422', $e->getMessage());
        }
        $this->assertTrue(app(PipelineHealth::class)->get()['ok']);
    }

    public function test_an_empty_company_is_rejected_without_a_request(): void
    {
        Http::fake();

        foreach ([fn (AiNodeClient $n) => $n->facts('   ', 'acme.test', 'x'), fn (AiNodeClient $n) => $n->hook('', 'en', [], null)] as $call) {
            try {
                $call(app(AiNodeClient::class));
                $this->fail('expected AiNodeRejected');
            } catch (AiNodeRejected) {
                // expected
            }
        }
        Http::assertNothingSent();
    }

    public function test_an_answer_without_the_contract_keys_is_unavailable(): void
    {
        Http::fake([
            'node.test/outreach/facts' => Http::response('{}', 200, ['Content-Type' => 'application/json']),
            'node.test/outreach/hook' => Http::response(['sentence' => 'x'], 200),
        ]);

        foreach ([fn (AiNodeClient $n) => $n->facts('Acme', 'acme.test', 'x'), fn (AiNodeClient $n) => $n->hook('Acme', 'en', [], null)] as $call) {
            try {
                $call(app(AiNodeClient::class));
                $this->fail('expected AiNodeUnavailable');
            } catch (AiNodeUnavailable $e) {
                $this->assertStringContainsString('unexpected response from', $e->getMessage());
            }
        }
        $this->assertFalse(app(PipelineHealth::class)->get()['ok']);
    }

    public function test_requests_are_bounded_to_the_node_limits(): void
    {
        Http::fake([
            'node.test/outreach/facts' => Http::response(['what_they_do' => 'x', 'facts' => [], 'enough' => false, 'model' => 'm']),
            'node.test/outreach/hook' => Http::response(['ok' => true, 'sentence' => 'x', 'problems' => []]),
        ]);
        $node = app(AiNodeClient::class);

        $node->facts(str_repeat('A', 250), str_repeat('d', 300), str_repeat('t', 25_000));
        $node->hook(' Acme ', 'en', ['what_they_do' => str_repeat('w', 500), 'facts' => array_fill(0, 5, str_repeat('f', 300))], str_repeat('c', 150));

        Http::assertSent(fn (Request $r) => $r->url() === 'http://node.test/outreach/facts'
            && $r['company'] === str_repeat('A', 200) && $r['domain'] === str_repeat('d', 255) && $r['text'] === str_repeat('t', 20_000));
        Http::assertSent(fn (Request $r) => $r->url() === 'http://node.test/outreach/hook'
            && $r['company'] === 'Acme' && $r['what_they_do'] === str_repeat('w', 400)
            && $r['facts'] === array_fill(0, 3, str_repeat('f', 160)) && $r['city'] === str_repeat('c', 120));
    }

    public function test_a_failing_health_write_does_not_mask_the_answer(): void
    {
        Exceptions::fake();
        DB::connection('advisor')->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'outreach_send_state') && preg_match('/^\s*(insert|update)/i', $query) === 1) {
                throw new RuntimeException('health store down');
            }
        });
        Http::fake([
            'node.test/outreach/facts' => Http::response(['what_they_do' => 'Acme builds apps.', 'facts' => [], 'enough' => false, 'model' => 'm']),
            'node.test/outreach/hook' => Http::response(['detail' => 'ollama: down'], 503),
        ]);
        $node = app(AiNodeClient::class);

        $this->assertSame('Acme builds apps.', $node->facts('Acme', 'acme.test', 'x')['what_they_do']);
        try {
            $node->hook('Acme', 'en', [], null);
            $this->fail('expected AiNodeUnavailable');
        } catch (AiNodeUnavailable $e) {
            $this->assertStringContainsString('HTTP 503', $e->getMessage());
        }
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'health store down');
    }

    public function test_health_is_stamped_with_the_given_time(): void
    {
        $health = app(PipelineHealth::class);
        $stamp = fn (): string => (string) DB::connection('advisor')->table('outreach_send_state')
            ->where('key', 'pipeline_ai_node')->value('updated_at');

        $health->recordOk(Carbon::parse('2026-01-02T03:04:05+00:00'));
        $this->assertTrue(Carbon::parse($stamp())->equalTo(Carbon::parse('2026-01-02T03:04:05+00:00')));

        $health->recordDown('down', Carbon::parse('2026-02-03T04:05:06+00:00'));
        $this->assertTrue(Carbon::parse($stamp())->equalTo(Carbon::parse('2026-02-03T04:05:06+00:00')));
    }

    public function test_health_tells_a_running_node_from_a_down_one(): void
    {
        $client = app(AiNodeClient::class);
        $answers = [
            'ok' => [Http::response(['status' => 'ok', 'llm' => ['llm' => true]]), true],
            'no ollama' => [Http::response(['status' => 'ok', 'llm' => ['llm' => false, 'error' => 'refused']]), false],
            'model not pulled' => [Http::response(['status' => 'ok', 'llm' => ['llm' => true, 'model' => 'qwen3.6', 'ready' => false]]), false],
            'model ready' => [Http::response(['status' => 'ok', 'llm' => ['llm' => true, 'model' => 'qwen3.6', 'ready' => true]]), true],
            'error status' => [Http::response('down', 503), false],
            'not json' => [Http::response('<html>proxy</html>', 200), false],
            'no connection' => [Http::failedConnection('refused'), false],
        ];

        $current = null;
        Http::fake(function () use (&$current) {
            return $current;
        });
        foreach ($answers as $case => [$answer, $healthy]) {
            $current = $answer;
            $this->assertSame($healthy, $client->healthy(), $case);
        }
        Http::assertSent(fn (Request $r): bool => $r->url() === 'http://node.test/health' && $r->method() === 'GET');
    }
}
