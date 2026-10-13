<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\ReplyLetters;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Threading headers of a reply letter (RFC 5322 §3.6.4): In-Reply-To is the Message-ID of the reply it answers;
 * References is the conversation so far — our letters and their replies, oldest first — ending with that reply.
 *
 * Inbound Message-IDs are outside data: one that is not a valid id is left out rather than breaking the send.
 */
final class ReplyThreading
{
    private const MAX_REFERENCES = 10;

    private const MAX_DEPTH = 10;

    /** @return array{in_reply_to: string, references: array<int, string>}|null null: nothing to thread under */
    public static function headers(Message $letter): ?array
    {
        $reply = $letter->reply_id === null ? null : Reply::query()->find($letter->reply_id);
        $parent = self::usable($reply?->imap_message_id);
        if ($reply === null || $parent === null) {
            Log::warning('outreach.reply_letter_unthreaded', ['message_id' => $letter->id, 'reply_id' => $letter->reply_id]);

            return null;
        }

        $chain = array_values(array_unique(array_filter(
            array_map(self::usable(...), self::chainOfReply($reply, self::MAX_DEPTH)),
            fn (?string $id): bool => $id !== null,
        )));

        return ['in_reply_to' => $parent, 'references' => array_slice($chain, -self::MAX_REFERENCES)];
    }

    /** @return array<int, ?string> */
    private static function chainOfReply(Reply $reply, int $depth): array
    {
        $letter = $reply->message_id === null ? null : Message::query()->find($reply->message_id);

        return [...self::chainOfLetter($letter, $depth - 1), $reply->imap_message_id];
    }

    /** @return array<int, ?string> */
    private static function chainOfLetter(?Message $letter, int $depth): array
    {
        if ($letter === null || $depth <= 0) {
            return [];
        }

        if ($letter->isReplyLetter()) {
            $answered = $letter->reply_id === null ? null : Reply::query()->find($letter->reply_id);

            return [...($answered === null ? [] : self::chainOfReply($answered, $depth - 1)), $letter->message_id_header];
        }

        if ($letter->series_id !== null && $letter->sequence_step > 1) {
            $first = Message::query()->where('series_id', $letter->series_id)->where('sequence_step', 1)
                ->whereNotNull('message_id_header')->value('message_id_header');

            return [$first, $letter->message_id_header];
        }

        return [$letter->message_id_header];
    }

    /** The id without angle brackets, or null when it is empty or not a valid id. */
    private static function usable(?string $id): ?string
    {
        $id = trim((string) $id, " <>\t\r\n");
        if ($id === '') {
            return null;
        }

        try {
            new Address($id);

            return $id;
        } catch (Throwable) {
            return null;
        }
    }
}
