<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\OAuth;

use RuntimeException;

/**
 * An OAuth protocol error (RFC 6749 §4.1.2.1 / §5.2).
 *
 * `redirectable` = the client and redirect_uri were verified, so the error may
 * be sent back to the client; otherwise it must be shown to the user and the
 * browser must NOT be redirected (open-redirect protection).
 */
final class OAuthError extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly bool $redirectable = false,
        public readonly int $status = 400,
    ) {
        parent::__construct($description);
    }

    /** @return array{error: string, error_description: string} */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
