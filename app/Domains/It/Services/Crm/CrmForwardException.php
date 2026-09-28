<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Crm;

use RuntimeException;

/** A lead cannot be forwarded for a reason retrying will not fix. */
final class CrmForwardException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
