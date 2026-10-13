<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Models;

use App\Domains\Advisor\Outreach\Models\Concerns\WritesTimezoneOffset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A letter to a contact: a step of a cold sequence (letter_kind `sequence`, steps 1-3), or a personal answer to one
 * of the contact's replies (letter_kind `reply`, `reply_id` set, sequence_step 0, no series). Sequence drafts wait in
 * the approval queue; reply letters are reviewed and approved in «Жавоблар». Only a person approves, in the UI.
 *
 * On approval `body_hash = sha256(subject + "\n" + body)` is stored; editing an
 * approved message returns it to draft. Stage 3 sends only when the current
 * hash still matches.
 */
class Message extends Model
{
    use HasUuids;
    use WritesTimezoneOffset;

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const SENT = 'sent';

    public const BOUNCED = 'bounced';

    public const REPLIED = 'replied';

    public const CANCELLED = 'cancelled';

    /** Claimed by a send worker; never touched by anything else meanwhile. */
    public const SENDING = 'sending';

    /** Permanent SMTP failure or retries exhausted. */
    public const FAILED = 'failed';

    /** Connection dropped after DATA: delivery unknown, a person decides (never auto-resent). */
    public const SEND_UNKNOWN = 'send_unknown';

    /** A step of a cold sequence (every letter before reply letters existed). */
    public const KIND_SEQUENCE = 'sequence';

    /** A personal answer to an inbound reply (ReplyLetterService). */
    public const KIND_REPLY = 'reply';

    /** Statuses after which a reply letter no longer occupies its reply (a new draft may be written). */
    public const RELEASED = [self::CANCELLED, self::REJECTED, self::FAILED];

    protected $connection = 'advisor';

    protected $table = 'outreach_messages';

    protected $fillable = [
        'contact_id', 'sequence_step', 'language', 'subject', 'body', 'body_hash', 'status',
        'approved_by_user_id', 'approved_at', 'rejected_by_user_id', 'rejected_at', 'reject_reason',
        'scheduled_for', 'sent_at', 'smtp_message_id', 'created_by', 'series_id', 'letter_kind', 'reply_id',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['letter_kind' => self::KIND_SEQUENCE];

    protected $casts = [
        'sequence_step' => 'integer',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'scheduled_for' => 'datetime',
        'sent_at' => 'datetime',
        'claimed_at' => 'datetime',
        'send_attempts' => 'integer',
    ];

    /**
     * Invariants that hold no matter which code path saves the message:
     *  - body_hash always matches subject+body;
     *  - changing the text of an approved message drops the approval, so an
     *    approved hash can never cover text nobody approved (CLAUDE.md rule 1).
     */
    protected static function booted(): void
    {
        static::saving(static function (self $message): void {
            $textChanged = $message->isDirty(['subject', 'body']);

            if ($message->exists && $textChanged && $message->getOriginal('status') === self::APPROVED) {
                $message->status = self::DRAFT;
                $message->approved_by_user_id = null;
                $message->approved_at = null;
            }

            $message->body_hash = $message->currentHash();
        });
    }

    public static function hashOf(string $subject, string $body): string
    {
        return hash('sha256', $subject."\n".$body);
    }

    public function currentHash(): string
    {
        return self::hashOf((string) $this->subject, (string) $this->body);
    }

    public function isReplyLetter(): bool
    {
        return $this->letter_kind === self::KIND_REPLY;
    }

    /**
     * Only cold-sequence letters: what approval planning, warm-up usage, caps and series logic count.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSequenceLetters(Builder $query): void
    {
        $query->where($query->qualifyColumn('letter_kind'), self::KIND_SEQUENCE);
    }

    /** @param  Builder<self>  $query */
    public function scopeReplyLetters(Builder $query): void
    {
        $query->where($query->qualifyColumn('letter_kind'), self::KIND_REPLY);
    }

    /** @return BelongsTo<Reply, $this> the inbound reply a reply letter answers */
    public function answeredReply(): BelongsTo
    {
        return $this->belongsTo(Reply::class, 'reply_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return HasMany<Reply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(Reply::class, 'message_id');
    }
}
