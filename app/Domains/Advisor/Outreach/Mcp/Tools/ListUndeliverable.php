<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Mcp\Tools;

use App\Domains\Advisor\Outreach\Mcp\OutreachTool;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\Sending\UndeliverableLetters;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_undeliverable')]
#[Description('Letters of the last 30 days that could not be delivered and were set aside, newest first. reason: address_dead (the address does not exist), rejected (the receiver refused this address, e.g. a group mailbox closed to outsiders), send_failed, contact_inactive, suppressed, provider_held (the recipient\'s mail provider refuses our server for now; it retries by itself, do nothing). For address_dead / rejected: find another decision-maker at the same company (upsert_contact with a verified email) and create_series for that contact.')]
#[IsReadOnly]
class ListUndeliverable extends OutreachTool
{
    private const LIMIT = 100;

    public function handle(Request $request, OutreachGate $gate, UndeliverableLetters $letters): Response
    {
        return $this->read(function () use ($gate, $letters): array {
            $gate->require($this->actor(), OutreachGate::VIEW);

            return ['items' => $letters->query($this->actor(), Carbon::now())->limit(self::LIMIT)->get()
                ->map(fn (Message $m): array => $letters->present($m))->all()];
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
