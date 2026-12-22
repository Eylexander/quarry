<?php

declare(strict_types=1);

namespace Quarry\Settings;

/** The settings Quarry can explain, in resources/lang. Which of them a server has is up to its version. */
final class Schema
{
    public const array GROUPS = ['general', 'world', 'players', 'advanced'];

    private const int ANY = 2_147_483_647;

    /** @var array<string, Setting>|null */
    private static ?array $settings = null;

    /** @return array<string, Setting> by key, in the order in which they are shown */
    public static function settings(): array
    {
        return self::$settings ??= array_column(self::define(), null, 'key');
    }

    public static function of(string $key): Setting
    {
        return self::settings()[$key]
            ?? new Setting($key, 'advanced', preg_match('/password|secret/i', $key) === 1 ? 'secret' : 'text', isKnown: false);
    }

    /** @return list<Setting> */
    private static function define(): array
    {
        $switch = fn (string $group, string $key): Setting => new Setting($key, $group, 'switch');
        $number = fn (string $group, string $key, int $min, int $max): Setting => new Setting($key, $group, 'number', min: $min, max: $max);
        $select = fn (string $group, string $key, array $options): Setting => new Setting($key, $group, 'select', $options);
        $text = fn (string $group, string $key, string $type = 'text'): Setting => new Setting($key, $group, $type);

        return [
            $text('general', 'motd', 'motd'),
            $number('general', 'max-players', 0, self::ANY),
            $select('general', 'difficulty', ['peaceful', 'easy', 'normal', 'hard']),
            $select('general', 'gamemode', ['survival', 'creative', 'adventure', 'spectator']),
            $switch('general', 'force-gamemode'),
            $switch('general', 'hardcore'),
            $switch('general', 'pvp'),
            $switch('general', 'allow-flight'),
            $number('general', 'view-distance', 2, 32),
            $number('general', 'simulation-distance', 3, 32),
            $number('general', 'pause-when-empty-seconds', -1, self::ANY),
            $text('general', 'server-port'),
            $text('general', 'server-ip'),

            $text('world', 'level-name'),
            $text('world', 'level-seed'),
            $select('world', 'level-type', ['minecraft:normal', 'minecraft:flat', 'minecraft:large_biomes', 'minecraft:amplified']),
            $text('world', 'generator-settings'),
            $switch('world', 'generate-structures'),
            $switch('world', 'allow-nether'),
            $switch('world', 'spawn-monsters'),
            $switch('world', 'spawn-animals'),
            $switch('world', 'spawn-npcs'),
            $number('world', 'spawn-protection', 0, self::ANY),
            $number('world', 'max-world-size', 1, 29_999_984),
            $switch('world', 'enable-command-block'),

            $switch('players', 'white-list'),
            $switch('players', 'enforce-whitelist'),
            $switch('players', 'online-mode'),
            $switch('players', 'enforce-secure-profile'),
            $switch('players', 'prevent-proxy-connections'),
            $number('players', 'player-idle-timeout', 0, self::ANY),
            $select('players', 'op-permission-level', ['1', '2', '3', '4']),
            $switch('players', 'hide-online-players'),

            $text('advanced', 'resource-pack'),
            $text('advanced', 'resource-pack-sha1'),
            $text('advanced', 'resource-pack-id'),
            $text('advanced', 'resource-pack-prompt'),
            $switch('advanced', 'require-resource-pack'),
            $number('advanced', 'entity-broadcast-range-percentage', 10, 1000),
            $number('advanced', 'max-tick-time', -1, PHP_INT_MAX),
            $number('advanced', 'network-compression-threshold', -1, self::ANY),
            $number('advanced', 'rate-limit', 0, self::ANY),
            $number('advanced', 'function-permission-level', 1, 4),
            $switch('advanced', 'broadcast-console-to-ops'),
            $switch('advanced', 'broadcast-rcon-to-ops'),
            $switch('advanced', 'enable-status'),
            $switch('advanced', 'enable-query'),
            $switch('advanced', 'enable-rcon'),
            $text('advanced', 'rcon.password', 'secret'),
            $number('advanced', 'rcon.port', 1, 65_535),
            $number('advanced', 'query.port', 1, 65_535),
            $switch('advanced', 'accepts-transfers'),
            $switch('advanced', 'log-ips'),
            $number('advanced', 'max-chained-neighbor-updates', -self::ANY, self::ANY),
            $switch('advanced', 'enable-jmx-monitoring'),
            $switch('advanced', 'use-native-transport'),
            $switch('advanced', 'sync-chunk-writes'),
        ];
    }
}
