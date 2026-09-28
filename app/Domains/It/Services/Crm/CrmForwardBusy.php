<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Crm;

use RuntimeException;

/** Another worker holds the forward lock for this lead; retry later. */
final class CrmForwardBusy extends RuntimeException {}
