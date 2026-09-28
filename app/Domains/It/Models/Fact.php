<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\FactValueParser;
use App\Domains\It\Support\LocalizedText;
use Illuminate\Validation\ValidationException;

/**
 * One entry of the facts registry (content/facts.yaml). Every number or claim
 * on the site is a fact reference.
 *
 * Invariants (enforced here, not only in the CMS form):
 *  - `number/prefix/suffix` are always derived from `value.en`;
 *  - a published fact needs a source;
 *  - an unverified fact becomes published only through an explicit
 *    verification (`markVerified()`), which records who and when.
 *
 * @property string $id
 * @property array<string, ?string> $value
 * @property string $status
 */
class Fact extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;

    protected $table = 'facts';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @var list<string> */
    protected array $localized = ['value', 'label'];

    protected $fillable = [
        'id', 'value', 'label', 'quote', 'source', 'source_title', 'source_url', 'valid_as_of',
        'scope', 'category', 'region', 'notes', 'status', 'sort',
    ];

    protected $casts = [
        'number' => 'decimal:6',
        'sort' => 'integer',
        'verified_at' => 'datetime',
    ];

    /** Set by markVerified(): allows the unverified -> published transition once. */
    private bool $verificationConfirmed = false;

    protected static function booted(): void
    {
        static::saving(function (Fact $fact): void {
            $fact->deriveNumber();
            $fact->assertPublishable();
        });
    }

    /**
     * Confirm the source was checked: required to publish an unverified fact.
     * Records the verifier on save.
     */
    public function markVerified(?string $userId): static
    {
        $this->verificationConfirmed = true;
        $this->verified_at = now();
        $this->verified_by = $userId;

        return $this;
    }

    private function deriveNumber(): void
    {
        $parsed = FactValueParser::parse(LocalizedText::resolve($this->value, 'en'));
        $this->number = $parsed['number'];
        $this->prefix = $parsed['prefix'];
        $this->suffix = $parsed['suffix'];
    }

    private function assertPublishable(): void
    {
        if ($this->status !== ContentStatus::PUBLISHED) {
            return;
        }

        if (blank($this->source) && blank($this->source_url)) {
            throw ValidationException::withMessages([
                'source' => 'A published fact needs a source (document or URL).',
            ]);
        }

        $wasUnverified = $this->exists && $this->getOriginal('status') === ContentStatus::UNVERIFIED;
        if ($wasUnverified && ! $this->verificationConfirmed) {
            throw ValidationException::withMessages([
                'status' => 'An unverified fact can only be published after confirming its source was verified.',
            ]);
        }
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        // Facts are embedded in page sections as well as the facts list.
        return ['facts', 'pages'];
    }
}
