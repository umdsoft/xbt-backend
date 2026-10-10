<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\Sending\WarmupHold;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Owner rule (2026-10-10): when a NEW provider block arrives while a mailbox
 * is still warming up, its level is held for 48 h instead of climbing into
 * the block. Its warm-up start moves two days later; today's cap never drops.
 */
class WarmupHoldTest extends OutreachTestCase
{
    private const TODAY = '2026-10-10';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'outreach.send.warmup' => [100, 400, 400, 500, 600, 750, 900, 1000],   // production ramp
            'outreach.send.warmup_step_days' => 1,
            'outreach.send.cap_timezone' => 'Asia/Tashkent',
        ]);
        $this->travelTo(Carbon::parse(self::TODAY.' 06:00:00', 'UTC'));        // 11:00 in Tashkent
    }

    private function sender(?string $startedOn, int $max = 1000): Sender
    {
        return Sender::query()->create([
            'email' => 'hold'.Str::lower(Str::random(6)).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Team',
            'warmup_started_on' => $startedOn, 'daily_cap_max' => $max, 'active' => true,
        ]);
    }

    private function day(string $date): Carbon
    {
        return Carbon::parse($date, 'Asia/Tashkent');
    }

    private function hold(?Sender $sender): bool
    {
        return app(WarmupHold::class)->apply($sender?->id, 'pphosted.com', 'policy_block:5.0.0', now());
    }

    /** @return array<int, int> caps from today on */
    private function caps(Sender $sender, int $days): array
    {
        return array_map(fn (int $i): int => $sender->capOn($this->day(self::TODAY)->addDays($i)), range(0, $days - 1));
    }

    public function test_a_new_block_holds_the_current_warmup_level_for_48_hours(): void
    {
        $sender = $this->sender('2026-10-07');   // day 3 of the ramp
        $this->assertSame([500, 600, 750, 900, 1000], $this->caps($sender, 5));

        $this->assertTrue($this->hold($sender));

        $sender = $sender->fresh();
        $this->assertSame('2026-10-09', $sender->warmup_started_on?->toDateString(), 'the start moves two days later');
        $this->assertSame([500, 500, 500, 600, 750], $this->caps($sender, 5), 'today\'s level for 48 h, then the ramp goes on');

        $audit = AuditEntry::query()->where('action', 'sender.warmup_held')->where('entity_id', $sender->id)->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame('pphosted.com', $audit->payload_json['provider']);
        $this->assertSame('policy_block:5.0.0', $audit->payload_json['reason']);
        $this->assertSame(500, $audit->payload_json['cap']);
        $this->assertEquals(['from' => '2026-10-07', 'to' => '2026-10-09'], $audit->payload_json['warmup_started_on'], 'jsonb reorders keys');
    }

    public function test_the_hold_never_lowers_todays_cap(): void
    {
        // Including a mailbox that started today or yesterday: its start moves into the future.
        foreach (range(0, 7) as $daysIn) {
            $sender = $this->sender(Carbon::parse(self::TODAY)->subDays($daysIn)->toDateString());
            [$today] = $this->caps($sender, 1);

            $this->hold($sender);

            $after = $this->caps($sender->fresh(), 3);
            $this->assertSame($today, $after[0], "day {$daysIn}: today's cap");
            $this->assertGreaterThanOrEqual($today, min($after), "day {$daysIn}: the next days never go below it");
        }
    }

    public function test_nothing_is_held_once_the_ramp_is_finished(): void
    {
        $done = $this->sender('2026-09-01');                // past the ramp: 1000 = its maximum
        $capped = $this->sender('2026-10-09', max: 400);    // day 1 already reaches its own maximum

        $this->assertFalse($this->hold($done));
        $this->assertFalse($this->hold($capped));

        $this->assertSame('2026-09-01', $done->fresh()->warmup_started_on?->toDateString());
        $this->assertSame('2026-10-09', $capped->fresh()->warmup_started_on?->toDateString());
        $this->assertFalse(AuditEntry::query()->where('action', 'sender.warmup_held')->whereIn('entity_id', [$done->id, $capped->id])->exists());
    }

    public function test_the_level_is_held_at_most_once_per_48_hours(): void
    {
        $sender = $this->sender('2026-10-07');
        $this->assertTrue($this->hold($sender));

        $this->travel(47)->hours();
        $this->assertFalse($this->hold($sender->fresh()), 'a second block within 48 h');
        $this->assertSame('2026-10-09', $sender->fresh()->warmup_started_on?->toDateString());

        $this->travel(2)->hours();                            // 49 h after the first hold
        $day = $this->day(self::TODAY)->addDays(2);
        $before = $sender->fresh()->capOn($day);
        $this->assertTrue($this->hold($sender->fresh()));
        $this->assertSame('2026-10-11', $sender->fresh()->warmup_started_on?->toDateString());
        $this->assertSame($before, $sender->fresh()->capOn($day), 'the second hold keeps the level too');
        $this->assertSame(2, AuditEntry::query()->where('action', 'sender.warmup_held')->where('entity_id', $sender->id)->count());
    }

    public function test_a_mailbox_that_never_sent_or_a_letter_without_mailbox_is_left_alone(): void
    {
        $fresh = $this->sender(null);

        $this->assertFalse($this->hold($fresh));
        $this->assertFalse($this->hold(null));
        $this->assertNull($fresh->fresh()->warmup_started_on);
    }

    public function test_restarting_the_warmup_forgets_an_earlier_hold(): void
    {
        // RUNBOOK-send: a person may reset warmup_started_on to NULL; the next live letter restarts the ramp.
        $sender = $this->sender('2026-10-07');
        $this->hold($sender);
        $sender->forceFill(['warmup_started_on' => null])->save();

        Sender::startWarmup($sender->id, $this->day(self::TODAY));

        $sender = $sender->fresh();
        $this->assertNull($sender->warmup_held_at);
        $this->assertSame([100, 400], $this->caps($sender, 2), 'a plain new ramp');
    }
}
