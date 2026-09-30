<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Brief 2026-09-30 §3: outreach:contacts-tidy, every day at 01:00 Tashkent time. */
class ContactsTidyCommandTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $now = (new Company)->fromDateTime(now());
        Company::query()->where('stage', Stage::FOUND)->update(['created_at' => $now, 'stage_changed_at' => $now]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['*' => Http::response('', 404)]);
    }

    private function oldLead(): Company
    {
        $company = $this->company($this->viloyat(), ['domain' => 'cmd-'.Str::lower(Str::random(8)).'.test']);
        $company->forceFill(['created_at' => now()->subDays(5), 'stage_changed_at' => now()->subDays(5)])->save();

        return $company;
    }

    public function test_it_is_scheduled_daily_at_one_in_tashkent_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $e): bool => str_contains((string) $e->command, 'outreach:contacts-tidy'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 1 * * *', $event->expression);
        $this->assertSame('Asia/Tashkent', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_it_does_nothing_while_disabled(): void
    {
        config(['outreach.tidy.enabled' => false]);
        $lead = $this->oldLead();

        $this->artisan('outreach:contacts-tidy')->expectsOutputToContain('Contacts tidy is off')->assertSuccessful();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        Http::assertNothingSent();
    }

    public function test_a_run_prints_and_logs_its_summary(): void
    {
        config(['outreach.tidy.enabled' => true]);
        $lead = $this->oldLead();
        Log::spy();

        $this->artisan('outreach:contacts-tidy')
            ->expectsOutputToContain('emails found 0; archived 1 (no_email_on_site 0, no_site 1, site_moved 0, site_unreachable 0, site_blocked 0); unreachable 0; blocked 0; skipped 0; failed 0; stopped: no')
            ->assertSuccessful();

        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage);
        Log::shouldHaveReceived('info')->with('outreach.tidy.finished', Mockery::on(fn (array $c): bool => $c['archived']['no_site'] === 1))->once();
        $this->assertTrue(Cache::lock('outreach:contacts-tidy', 1)->get(), 'the lock is released');
    }

    public function test_the_batch_setting_caps_the_run(): void
    {
        config(['outreach.tidy.enabled' => true, 'outreach.tidy.batch' => 1]);
        $leads = [$this->oldLead(), $this->oldLead()];

        $this->artisan('outreach:contacts-tidy')->assertSuccessful();

        $this->assertSame(1, collect($leads)->filter(fn (Company $l): bool => $l->fresh()->stage === Stage::CLOSED_NO_CONTACT)->count());
    }

    public function test_a_run_in_progress_blocks_another(): void
    {
        config(['outreach.tidy.enabled' => true]);
        $lead = $this->oldLead();
        $this->assertTrue(Cache::lock('outreach:contacts-tidy', 60)->get());

        $this->artisan('outreach:contacts-tidy')->expectsOutputToContain('Another contacts tidy run is in progress.')->assertSuccessful();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
    }

    public function test_the_settings_have_their_defaults(): void
    {
        $config = require base_path('config/outreach.php');

        $this->assertSame(['enabled' => true, 'batch' => 300, 'minutes' => 240], $config['tidy']);
    }
}
