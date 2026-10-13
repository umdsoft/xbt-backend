<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Mcp\Tools;

use App\Domains\Advisor\Outreach\Mcp\OutreachTool;
use App\Domains\Advisor\Outreach\Services\ReplyLetters\ReplyDraftRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('finish_reply_draft_request')]
#[Description('Close a person\'s «AI билан жавоб тайёрлаш» request after drafting reply letters for it: the web UI then shows "ready: N drafts". Call it once, at the very end, with the request id you were given, how many drafts you saved with draft_reply_letter (drafted) and how many replies you left without a draft (skipped), plus a short note for the person (e.g. why some were skipped). It changes no letter and sends nothing; a person still reviews and approves every draft in «Жавоблар».')]
class FinishReplyDraftRequest extends OutreachTool
{
    public function handle(Request $request, ReplyDraftRequest $requests): Response
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'drafted' => ['required', 'integer', 'min:0', 'max:10000'],
            'skipped' => ['required', 'integer', 'min:0', 'max:10000'],
            'note' => ['nullable', 'string', 'max:'.ReplyDraftRequest::NOTE_MAX],
        ]);

        return $this->write(fn (): array => ['request' => $requests->finish(
            $this->actor(), $data['id'], (int) $data['drafted'], (int) $data['skipped'], $data['note'] ?? null, Carbon::now(),
        )]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required()->description('The request id (from the PC poller prompt).'),
            'drafted' => $schema->integer()->min(0)->required(),
            'skipped' => $schema->integer()->min(0)->required(),
            'note' => $schema->string()->max(ReplyDraftRequest::NOTE_MAX),
        ];
    }
}
