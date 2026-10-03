<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Http\OutreachPresenter;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineRequest;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineStatus;
use App\Domains\Advisor\Outreach\Services\Sending\ProviderHolds;
use App\Domains\Advisor\Outreach\Services\Sending\SendingAdmin;
use App\Domains\Advisor\Outreach\Services\Sending\UndeliverableLetters;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Sending dashboard and controls (viloyat). Contract: docs/outreach/API-contract.md "Sending". */
class SendingController extends OutreachController
{
    public function __construct(
        OutreachGate $gate,
        OutreachPresenter $present,
        private readonly SendingAdmin $admin,
        private readonly UndeliverableLetters $undeliverable,
        private readonly ProviderHolds $holds,
        private readonly PipelineStatus $pipelineStatus,
        private readonly PipelineRequest $pipelineRequest,
    ) {
        parent::__construct($gate, $present);
    }

    /** Letters the campaign stepped over (bounced, failed, cancelled, provider-held), newest first. */
    public function undeliverable(Request $request): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::APPROVE);
        $page = $this->undeliverable->query($actor, Carbon::now())->paginate($this->perPage($request));

        return response()->json([
            'data' => $page->getCollection()->map(fn (Message $m) => $this->undeliverable->present($m))->all(),
            'meta' => $this->meta($page),
        ]);
    }

    public function overview(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $overview = $this->admin->overview($actor, Carbon::now());

        $unknown = Message::query()->with('contact.company.country')->where('status', Message::SEND_UNKNOWN)
            ->orderBy('claimed_at')->limit(50)->get();

        return response()->json($overview + [
            // Providers whose customers wait: by configuration, and automatically after a policy bounce.
            'hold_mx' => array_values((array) config('outreach.send.hold_mx', [])),
            'provider_holds' => $this->holds->active(Carbon::now()),
            'unknown' => $unknown->map(fn (Message $m) => $this->present->message($m) + [
                'last_error' => $m->last_error,
                'claimed_at' => $m->claimed_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function pause(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->admin->pause($this->actor($request), $data['reason']);

        return $this->overview($request);
    }

    public function resume(Request $request): JsonResponse
    {
        $this->admin->resume($this->actor($request));

        return $this->overview($request);
    }

    public function resetBreaker(Request $request): JsonResponse
    {
        $this->admin->resetBreaker($this->actor($request));

        return $this->overview($request);
    }

    public function addSender(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique(Sender::class, 'email')],
            'display_name' => ['required', 'string', 'max:120'],
            'daily_cap_max' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $sender = $this->admin->addSender($this->actor($request), $data);

        return response()->json(['sender' => ['id' => $sender->id, 'email' => $sender->email]], 201);
    }

    public function updateSender(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'daily_cap_max' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'display_name' => ['sometimes', 'string', 'max:120'],
            'resume' => ['sometimes', 'boolean'],
        ]);

        $sender = $this->admin->updateSender($this->actor($request), $id, $data);

        return response()->json(['sender' => ['id' => $sender->id, 'active' => $sender->active, 'paused_at' => $sender->paused_at?->toIso8601String()]]);
    }

    public function unqueue(Request $request, string $id): JsonResponse
    {
        $message = $this->admin->unqueue($this->actor($request), $id);

        return response()->json(['message' => $this->present->message($message->load('contact.company.country'))]);
    }

    public function resolveUnknown(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['outcome' => ['required', Rule::in([Message::SENT, Message::FAILED])]]);
        $message = $this->admin->resolveUnknown($this->actor($request), $id, $data['outcome']);

        return response()->json(['message' => $this->present->message($message->load('contact.company.country'))]);
    }

    /** Local-AI pipeline: node health, queue per step, drafted counts, parked leads (spec 2026-09-29 §7). */
    public function pipeline(Request $request): JsonResponse
    {
        $this->authorizeTo($request, OutreachGate::APPROVE);

        return response()->json($this->pipelineStatus->summary(Carbon::now()));
    }

    /**
     * «Хат тайёрлаш» on the Kanban column «Текширилди»: the local-AI pipeline works through every verified lead now
     * (PipelineRequest; outreach:pipeline --requested picks it up within a minute). Drafts only: approval stays with
     * a person, nothing is sent. Pressing again while a request is open starts nothing twice.
     */
    public function requestPipeline(Request $request): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::APPROVE);
        if (! (bool) config('outreach.pipeline.enabled')) {
            throw new RuleViolation(RuleViolation::PIPELINE_OFF, 'The local-AI pipeline is switched off.');
        }
        $this->pipelineRequest->open($actor, Carbon::now());

        return response()->json($this->pipelineStatus->summary(Carbon::now()));
    }

    public function retryPipeline(Request $request, string $id): JsonResponse
    {
        $actor = $this->authorizeTo($request, OutreachGate::APPROVE);

        return response()->json(['company' => $this->pipelineStatus->retry($actor, $id)]);
    }
}
