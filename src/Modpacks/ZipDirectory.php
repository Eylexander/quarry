<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

use Quarry\Text;

/**
 * Reads the list of files that every zip archive has at its end. With it, a modpack of hundreds
 * of megabytes can be looked into without downloading it.
 *
 * @phpstan-type Entry array{name: string, size: int, crc: string, method: int, packed: int, offset: int, link: bool}
 */
final class ZipDirectory
{
    /** The end record and the longest comment that can follow it. */
    public const int TAIL = 22 + 65_535;

    private const int MAX_ENTRIES = 50_000;

    /** The local header repeats the name and has extra fields of its own. */
    public const int LOCAL_HEADER = 30;

    /**
     * @param  string  $tail  the last bytes of the archive
     * @return array{offset: int, size: int, count: int} where the list is
     */
    public static function locate(string $tail): array
    {
        $at = strrpos($tail, "PK\x05\x06");
        if ($at === false || strlen($tail) - $at < 22) {
            throw new PackUnusable(Text::get('errors.pack_damaged_archive'));
        }

        $end = unpack('vcount/Vsize/Voffset', $tail, $at + 10);
        // Larger archives keep these numbers elsewhere and write the highest possible ones here.
        if ($end['count'] > self::MAX_ENTRIES || $end['offset'] === 0xFFFFFFFF) {
            throw new PackUnusable(Text::get('errors.pack_too_many'));
        }

        return ['offset' => $end['offset'], 'size' => $end['size'], 'count' => $end['count']];
    }

    /** @return list<Entry> */
    public static function entries(string $directory, int $count): array
    {
        $entries = [];
        $at = 0;
        for ($i = 0; $i < $count; $i++) {
            if (substr($directory, $at, 4) !== "PK\x01\x02" || strlen($directory) < $at + 46) {
                throw new PackUnusable(Text::get('errors.pack_damaged_list'));
            }

            $entry = unpack('vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vattributes/Voffset', $directory, $at + 10);
            $entries[] = [
                'name' => substr($directory, $at + 46, $entry['name']),
                'size' => $entry['size'],
                'crc' => sprintf('%08x', $entry['crc']),
                'method' => $entry['method'],
                'packed' => $entry['packed'],
                'offset' => $entry['offset'],
                'link' => ($entry['attributes'] >> 16 & 0o170000) === 0o120000,
            ];
            $at += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
        }

        return $entries;
    }

    /**
     * @param  Entry  $entry
     * @param  string  $bytes  the archive from the entry's offset on
     */
    public static function contents(array $entry, string $bytes): string
    {
        $header = strlen($bytes) >= self::LOCAL_HEADER ? unpack('vname/vextra', $bytes, 26) : throw new PackUnusable(Text::get('errors.pack_damaged'));
        $packed = substr($bytes, self::LOCAL_HEADER + $header['name'] + $header['extra'], $entry['packed']);
        $contents = match ($entry['method']) {
            0 => $packed,
            8 => @gzinflate($packed, $entry['size'] + 1),
            default => false,
        };

        return $contents !== false && strlen($contents) === $entry['size'] && hash('crc32b', $contents) === $entry['crc']
            ? $contents
            : throw new PackUnusable(Text::get('errors.pack_damaged_index'));
    }
}
