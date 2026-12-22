<?php

declare(strict_types=1);

namespace Quarry\Platform;

/** Guesses the software from the egg, for servers whose log says nothing yet. */
final class EggReader
{
    /** Longer names first: "neoforge" contains "forge". */
    private const array NAMES = ['neoforge', 'forge', 'fabric', 'quilt', 'purpur', 'folia', 'paper', 'spigot', 'velocity', 'waterfall', 'bungeecord'];

    public const array VERSION_VARIABLES = ['MINECRAFT_VERSION', 'MC_VERSION', 'VANILLA_VERSION', 'DL_VERSION'];

    /** FABRIC_VERSION is not one: it is the version of the installer. */
    public const array LOADER_VARIABLES = ['LOADER_VERSION', 'FABRIC_LOADER_VERSION', 'QUILT_LOADER_VERSION'];

    /** @param array<string, string|null> $variables */
    public static function read(string $egg, array $variables): ?Detection
    {
        $software = null;
        foreach (self::NAMES as $name) {
            if (stripos($egg, $name) !== false) {
                $software = $name;
                break;
            }
        }

        $software ??= array_key_exists('FABRIC_VERSION', $variables) ? 'fabric' : null;
        if ($software === null) {
            return null;
        }

        foreach (self::VERSION_VARIABLES as $variable) {
            if (self::isVersion($variables[$variable] ?? null)) {
                return new Detection($software, $variables[$variable]);
            }
        }

        return new Detection($software);
    }

    /** "latest", "snapshot" and an empty value name no version. */
    public static function isVersion(?string $value): bool
    {
        return $value !== null && preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $value) === 1;
    }
}
