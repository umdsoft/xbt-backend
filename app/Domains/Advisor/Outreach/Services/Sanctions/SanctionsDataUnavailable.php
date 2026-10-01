<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use RuntimeException;

/** The OpenSanctions data could not be fetched, checked or stored; the message says why (English, for the log and panel). */
final class SanctionsDataUnavailable extends RuntimeException {}
