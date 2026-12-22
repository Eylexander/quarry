<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

/** The paths in a modpack come from its author and become files on the server. */
final class PackPath
{
    /** What only the game of a player uses. */
    private const string CLIENT_ONLY = '~^(?:(?:resourcepacks|shaderpacks|screenshots|saves)/|options\.txt$)~D';

    /** Whether the path stays inside the folder it is used in, and out of Quarry's own. */
    public static function isSafe(string $path): bool
    {
        if ($path === '' || strlen($path) > 1000 || preg_match('/[\\\\\x00-\x1f\x7f]/', $path) === 1 || str_starts_with($path, '.quarry-')) {
            return false;
        }

        foreach (explode('/', $path) as $part) {
            if (in_array($part, ['', '.', '..'], true) || strlen($part) > 255) {
                return false;
            }
        }

        return true;
    }

    public static function isClientOnly(string $path): bool
    {
        return preg_match(self::CLIENT_ONLY, $path) === 1;
    }
}
