<?php

declare(strict_types=1);

namespace Quarry\Sources;

/** The number by which CurseForge knows a file: MurmurHash2 of everything in it except whitespace. */
final class Fingerprint
{
    private const int M = 0x5BD1E995;

    /** A multiple of four, as the hash works on four bytes at a time. */
    private const int CHUNK = 262_144;

    public static function of(string $path): int
    {
        // The length is needed first.
        $length = 0;
        foreach (self::chunks($path) as $chunk) {
            $length += strlen($chunk);
        }

        $hash = 1 ^ ($length & 0xFFFFFFFF);
        $rest = '';
        foreach (self::chunks($path) as $chunk) {
            $chunk = $rest.$chunk;
            $whole = strlen($chunk) & ~3;
            $rest = substr($chunk, $whole);
            foreach (unpack('V*', substr($chunk, 0, $whole)) ?: [] as $word) {
                $word = $word * self::M & 0xFFFFFFFF;
                $word ^= $word >> 24;
                $hash = ($hash * self::M & 0xFFFFFFFF) ^ ($word * self::M & 0xFFFFFFFF);
            }
        }

        if ($rest !== '') {
            $hash = ($hash ^ unpack('V', str_pad($rest, 4, "\0"))[1]) * self::M & 0xFFFFFFFF;
        }

        $hash = ($hash ^ $hash >> 13) * self::M & 0xFFFFFFFF;

        return $hash ^ $hash >> 15;
    }

    /** @return iterable<string> */
    private static function chunks(string $path): iterable
    {
        $file = fopen($path, 'rb') ?: throw new \RuntimeException("Cannot read {$path}.");
        try {
            while (! feof($file)) {
                yield str_replace(["\t", "\n", "\r", ' '], '', (string) fread($file, self::CHUNK));
            }
        } finally {
            fclose($file);
        }
    }
}
