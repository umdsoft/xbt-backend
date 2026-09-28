<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Crm;

/** Outcome of LeadCrmForwarder::forward(). */
final class CrmForwardResult
{
    public const FORWARDED = 'forwarded';

    public const SKIPPED = 'skipped';

    public const REJECTED = 'rejected';

    private function __construct(
        public readonly string $outcome,
        public readonly ?string $reason = null,
        public readonly ?string $message = null,
        public readonly ?string $companyId = null,
        public readonly ?string $contactId = null,
        public readonly ?string $touchId = null,
        public readonly bool $companyCreated = false,
    ) {}

    public static function forwarded(string $companyId, ?string $contactId, string $touchId, bool $companyCreated): self
    {
        return new self(self::FORWARDED, companyId: $companyId, contactId: $contactId, touchId: $touchId, companyCreated: $companyCreated);
    }

    public static function skipped(string $reason, ?string $companyId = null): self
    {
        return new self(self::SKIPPED, $reason, companyId: $companyId);
    }

    public static function rejected(string $reason, string $message): self
    {
        return new self(self::REJECTED, $reason, $message);
    }

    public function isForwarded(): bool
    {
        return $this->outcome === self::FORWARDED;
    }
}
