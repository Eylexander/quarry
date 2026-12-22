<?php

declare(strict_types=1);

namespace Quarry\Wings;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use HashContext;
use Psr\Http\Message\StreamInterface;

/** Hashes what is read through it. It can be read once. */
final class HashedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private readonly HashContext $hash;

    public function __construct(private StreamInterface $stream, string $algorithm)
    {
        $this->hash = hash_init($algorithm);
    }

    public function read(int $length): string
    {
        $chunk = $this->stream->read($length);
        hash_update($this->hash, $chunk);

        return $chunk;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    /** The hash of everything read so far. */
    public function digest(): string
    {
        return hash_final(hash_copy($this->hash));
    }
}
