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
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);   // only the SPA (same origin) may frame it
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        // Every other API response keeps the global default.
        $this->actingAs($this->viloyat(), 'sanctum')->getJson('/api/advisor/outreach/countries')
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'same-origin');

        $html = (string) $response->getContent();
        $this->assertStringContainsString('<title>Invitation &lt;to&gt; Khorezm</title>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('<a href="https://khorezm.example" ', $html);
        $this->assertStringContainsString('Jane Official', $html);
        // The letter carries no unsubscribe link (one-click lives in the header), so neither does the preview.
        $this->assertStringNotContainsString('/outreach/unsubscribe/', $html);
        $this->assertStringContainsString('simply reply', $html);
        $this->assertStringNotContainsString($m->contact_id, $html);
        $this->assertStringNotContainsString('signature=', $html);
    }

    public function test_missing_sender_identity_is_reported_in_a_header_not_in_the_letter(): void
    {
        config(['outreach.send.identity' => ['name' => '', 'title' => null, 'organization' => '', 'address' => '']]);
        $m = $this->letter($this->tuman());

        $response = $this->actingAs($this->viloyat(), 'sanctum')->get($this->url($m->id))->assertOk();
        $html = (string) $response->getContent();
        $visible = html_entity_decode(strip_tags((string) preg_replace('~<div style="display:none;.*?</div>~s', '', $html)));

        $this->assertSame('OUTREACH_SENDER_NAME,OUTREACH_SENDER_TITLE', $response->headers->get('X-Outreach-Identity-Missing'));
        foreach (['Placeholder', 'not set', 'OUTREACH_', '[', ']'] as $artefact) {
            $this->assertStringNotContainsString($artefact, $visible, $artefact);
        }
        $this->assertStringContainsString('Khorezm Regional Government · Urgench, Khorezm Region, Uzbekistan', $visible);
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
