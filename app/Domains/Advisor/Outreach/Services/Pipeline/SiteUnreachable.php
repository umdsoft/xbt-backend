<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use RuntimeException;

/**
 * A company website could not be reached at the network level (DNS, connect, timeout or the read's deadline,
 * HTTP 5xx, a cURL error): the site may be fine, so nothing is stored and the lead is read again later. The
 * opposite, a content outcome (4xx, not HTML, too little text, refused by the read rules), is WebsiteReader's null.
 * Not final: HostNotFound (a host that does not resolve) is one.
 */
class SiteUnreachable extends RuntimeException {}
