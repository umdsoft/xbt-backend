<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Services\Sending\Dns;
use App\Domains\Advisor\Outreach\Services\Sending\ProviderFamily;
use App\Domains\Advisor\Outreach\Services\Sending\ProviderHolds;
use App\Domains\Advisor\Outreach\Services\Sending\RecipientProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Which mail provider hosts a recipient's domain: its MOST PREFERRED MX host,
 * whatever order the resolver answers in (2026-10-10: jmait.my was taken for
 * Microsoft 365, its backup MX, and every Microsoft 365 lead was held).
 */
class RecipientProviderTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** @param  array<int, string>  $answers  MX answer data in the order the DoH resolver returns it */
    private function fakeMx(array $answers): void
    {
        Http::fake(['*' => Http::response([
            'Answer' => array_map(static fn (string $data): array => ['type' => 15, 'data' => $data], $answers),
        ])]);
    }

    public function test_mx_hosts_come_most_preferred_first_whatever_the_answer_order(): void
    {
        $this->fakeMx([
            '20 jmait-my.mail.protection.outlook.com.',
            '30 backup.jmait.test.',
            '10 mx2-us1.ppe-hosted.com.',
            '10 mx1-us1.ppe-hosted.com.',
        ]);

        $this->assertSame(
            ['mx1-us1.ppe-hosted.com', 'mx2-us1.ppe-hosted.com', 'jmait-my.mail.protection.outlook.com', 'backup.jmait.test'],
            (new Dns)->mx('jmait.test'),
        );
    }

    public function test_a_null_mx_is_no_mail_host(): void
    {
        $this->fakeMx(['0 .']);   // RFC 7505: the domain accepts no mail

        $this->assertSame([], (new Dns)->mx('nomail.test'));
    }

    public function test_the_provider_is_the_most_preferred_mx_not_the_first_answer(): void
    {
        $this->fakeMx(['20 jmait-my.mail.protection.outlook.com.', '10 mx1-us1.ppe-hosted.com.']);

        $this->assertSame('ppe-hosted.com', app(RecipientProvider::class)->providerOf('ceo@jmait.test'));
    }

    public function test_a_hold_on_the_backup_mx_provider_does_not_hold_the_domain(): void
    {
        $this->fakeMx(['20 jmait-my.mail.protection.outlook.com.', '10 mx1-us1.ppe-hosted.com.']);
        app(ProviderHolds::class)->hold('outlook.com', 'policy_block:5.7.1', now());

        $this->assertFalse(app(RecipientProvider::class)->isHeld('ceo@jmait.test'), 'Microsoft refusing us leaves a Proofpoint-filtered domain alone');
    }

    public function test_proofpoint_and_proofpoint_essentials_are_one_provider_family(): void
    {
        $this->assertSame('proofpoint', ProviderFamily::of('pphosted.com'));
        $this->assertSame('proofpoint', ProviderFamily::of('ppe-hosted.com'));
        $this->assertSame('outlook.com', ProviderFamily::of('outlook.com'), 'a provider outside the map is its own family');
        $this->assertSame('selfhosted.test', ProviderFamily::of('selfhosted.test'));
    }

    public function test_a_hold_on_one_proofpoint_service_holds_the_whole_family_under_its_own_key(): void
    {
        // One Proofpoint reputation system: "554 Blocked - see ipcheck.proofpoint.com" from either service.
        $this->fakeMx(['10 mx1-us1.ppe-hosted.com.']);
        app(ProviderHolds::class)->hold('pphosted.com', 'policy_block:5.0.0', now());

        $this->assertTrue(app(RecipientProvider::class)->isHeld('ceo@jmait.test'));
        $this->assertSame(['pphosted.com'], array_keys(app(ProviderHolds::class)->active(now())), 'the hold keeps the provider that refused');
    }
}
