<?php

namespace App\Services\WebsiteReader;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * The response body goes here while it downloads. It keeps at most $limit
 * bytes; the first write past the limit returns a short count, which makes
 * cURL abort the transfer. So an oversized or endless response is cut off
 * while streaming and is never held in memory or on disk.
 */
final class CappedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    /** @var StreamInterface */
    private $stream;

    private int $kept = 0;

    private bool $overflowed = false;

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
    }

    public function write($string): int
    {
        $length = strlen($string);
        $room = $this->limit - $this->kept;

        if ($length <= $room) {
            $this->kept += $length;

            return $this->stream->write($string);
        }

        if ($room > 0) {
            $this->stream->write(substr($string, 0, $room));
            $this->kept = $this->limit;
        }
        $this->overflowed = true;

        return max(0, $room);
    }

    public function overflowed(): bool
    {
        return $this->overflowed;
    }

    public function kept(): string
    {
        $this->stream->rewind();

        return $this->stream->getContents();
    }
}
