<?php

declare(strict_types=1);

namespace Quarry\Platform;

/**
 * Reads the software and Minecraft version from the start of a server log. The egg cannot
 * be trusted for this: its version variable is usually "latest".
 */
final class LogReader
{
    /** Everything before the message: "[12:00:00] [main/INFO] [some.Class]: [bootstrap] ". */
    private const string PREFIX = '^(?:\[[^\]\r\n]*\][ :]*)+';

    private const string VERSION = '(?<version>\d+\.\d+[\w.\-]*)';

    public static function read(string $log): ?Detection
    {
        // Each message starts its line, so chat ("<Steve> Loading Minecraft ...") never matches.
        if (self::match('Loading Minecraft '.self::VERSION.' with (?<name>Fabric|Quilt) Loader', $log, $found)
            || self::match('Loading (?<name>Paper|Purpur|Folia) .*for Minecraft '.self::VERSION, $log, $found)) {
            return new Detection(strtolower($found['name']), $found['version']);
        }

        if (self::match('Booting up Velocity ', $log, $found)) {
            return new Detection('velocity');
        }

        if (self::match('Enabled (?:BungeeCord|Waterfall) version ', $log, $found)) {
            return new Detection('bungeecord');
        }

        if (self::match('ModLauncher running: args \[(?<args>[^\]]*)\]', $log, $found)) {
            $version = preg_match('/--fml\.mcVersion, '.self::VERSION.'/', $found['args'], $arg) === 1 ? $arg['version'] : null;

            return new Detection(stripos($found['args'], 'neoforge') !== false ? 'neoforge' : 'forge', $version);
        }

        if (! self::match('Starting minecraft server version '.self::VERSION, $log, $found)) {
            return null;
        }

        $version = $found['version'];
        // "This server is running CraftBukkit version 4056-Spigot-..." is what Spigot prints.
        $software = self::match('This server is running (?<name>\w+) version (?<build>\S+)', $log, $found)
            ? strtolower($found['name'])
            : 'vanilla';
        if ($software === 'craftbukkit' && stripos($found['build'] ?? '', 'spigot') !== false) {
            $software = 'spigot';
        }

        return new Detection($software, $version);
    }

    /** The version of Fabric Loader or Quilt Loader. */
    public static function loader(string $log): ?string
    {
        return self::match('Loading Minecraft \S+ with (?:Fabric|Quilt) Loader (?<loader>\d[\w.\-+]*)', $log, $found) ? $found['loader'] : null;
    }

    /** @param array<string, string> $found */
    private static function match(string $message, string $log, ?array &$found): bool
    {
        return preg_match('~'.self::PREFIX.$message.'~m', $log, $found) === 1;
    }
}
