<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Last known state of the AI-node, shown on the Sending page. Stored next to
 * the sending switches in outreach_send_state (like ProviderHolds).
 */
final class PipelineHealth
{
    private const KEY = 'pipeline_ai_node';

    public function recordOk(Carbon $now): void
    {
        $this->write(['ok' => true, 'at' => $now->toIso8601String(), 'error' => null, 'last_ok_at' => $now->toIso8601String()], $now);
    }

    public function recordDown(string $error, Carbon $now): void
    {
        $this->write([
            'ok' => false,
            'at' => $now->toIso8601String(),
            'error' => mb_substr($error, 0, 300),
            'last_ok_at' => $this->get()['last_ok_at'] ?? null,
        ], $now);
    }

    /** @return array{ok: bool, at: string, error: ?string, last_ok_at: ?string}|null */
    public function get(): ?array
    {
        $raw = DB::connection('advisor')->table('outreach_send_state')->where('key', self::KEY)->value('value');
        $value = $raw === null ? null : json_decode((string) $raw, true);

        return is_array($value) ? $value : null;
    }

    /** @param  array<string, mixed>  $value */
    private function write(array $value, Carbon $now): void
    {
        DB::connection('advisor')->table('outreach_send_state')->updateOrInsert(
            ['key' => self::KEY],
            ['value' => json_encode($value), 'updated_at' => $now->toIso8601String()],
        );
    }
}
