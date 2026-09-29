<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use RuntimeException;

/**
 * WebsiteReader refused an answer whose declared length is above the cap (thrown in on_headers). A refusal by
 * the read rules, not a network failure, although cURL and the HTTP client report it wrapped as a transfer error.
 */
final class ResponseTooLarge extends RuntimeException {}
