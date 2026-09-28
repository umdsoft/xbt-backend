<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Models\User;
use Illuminate\Support\Str;

/** GET /messages/{id}/preview — the rendered HTML letter for approvers. */
class LetterPreviewTest extends OutreachTestCase
{
    private function url(string $id): string
    {
        return '/api/advisor/outreach/messages/'.$id.'/preview';
    }

    private function letter(User $owner, array $attrs = []): Message
    {
        return $this->draft($this->contact($this->company($owner, ['tier' => 'A'])), $attrs);
    }

    public function test_viloyat_gets_the_rendered_letter_as_html(): void
    {
        config(['outreach.send.identity' => ['name' => 'Jane Official', 'title' => 'Advisor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench']]);
        $m = $this->letter($this->tuman(), ['subject' => 'Invitation <to> Khorezm', 'body' => "Dear Jane,\n\n<script>alert(1)</script> https://khorezm.example"]);

        $response = $this->actingAs($this->viloyat(), 'sanctum')->get($this->url($m->id));

        $response->assertOk();
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);   // no scripts, no remote loads
        $this->assertStringContainsString('sandbox', $csp);
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $html = (string) $response->getContent();
        $this->assertStringContainsString('<title>Invitation &lt;to&gt; Khorezm</title>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('<a href="https://khorezm.example" ', $html);
        $this->assertStringContainsString('Jane Official', $html);
        // Sample link: the real unsubscribe URL shape, unsigned, so it cannot unsubscribe anyone.
        $this->assertStringContainsString('/api/outreach/unsubscribe/preview"', $html);
        $this->assertStringNotContainsString($m->contact_id, $html);
        $this->assertStringNotContainsString('signature=', $html);
    }

    public function test_missing_sender_identity_shows_visible_placeholders(): void
    {
        config(['outreach.send.identity' => ['name' => '', 'title' => null, 'organization' => 'Khorezm Regional Government', 'address' => '']]);
        $m = $this->letter($this->tuman());

        $html = (string) $this->actingAs($this->viloyat(), 'sanctum')->get($this->url($m->id))->assertOk()->getContent();

        $this->assertStringContainsString('[OUTREACH_SENDER_NAME not set]', $html);
        $this->assertStringContainsString('[OUTREACH_SENDER_TITLE not set]', $html);
        $this->assertStringContainsString('[OUTREACH_SENDER_ADDRESS not set]', $html);
        $this->assertStringContainsString('Khorezm Regional Government', $html);
    }

    public function test_tuman_previews_only_its_own_leads(): void
    {
        $owner = $this->tuman();
        $own = $this->letter($owner);
        $foreign = $this->letter($this->tuman());

        $this->actingAs($owner, 'sanctum')->get($this->url($own->id))->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson($this->url($foreign->id))->assertNotFound()->assertJsonPath('reason', 'not_found');
    }

    public function test_refused_without_outreach_access_or_for_unknown_ids(): void
    {
        $m = $this->letter($this->tuman());

        $this->getJson($this->url($m->id))->assertUnauthorized();
        $this->actingAs($this->bolinma(), 'sanctum')->getJson($this->url($m->id))->assertForbidden();
        $this->actingAs($this->viloyat(), 'sanctum')->getJson($this->url('not-a-uuid'))->assertNotFound();
        $this->actingAs($this->viloyat(), 'sanctum')->getJson($this->url((string) Str::uuid()))->assertNotFound();
    }
}
