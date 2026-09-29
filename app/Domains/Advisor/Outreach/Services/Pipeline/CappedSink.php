<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Download target of WebsiteReader's transport: keeps at most $limit bytes.
 * A write past the limit is cut short, and cURL stops a transfer on a short
 * write (CURLE_WRITE_ERROR), so nothing past the limit is downloaded.
 */
final class CappedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $kept = 0;

    private bool $truncated = false;

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+b'));
    }

    public function write(string $string): int
    {
        $room = $this->limit - $this->kept;
        if (strlen($string) > $room) {
            $this->truncated = true;
            $string = substr($string, 0, max(0, $room));
        }
        if ($string === '') {
            return 0;
        }
        $written = $this->stream->write($string);
        $this->kept += $written;

        return $written;
    }

    /** True once a write had to be cut: the page is longer than the limit. */
    public function truncated(): bool
    {
        return $this->truncated;
    }
}
