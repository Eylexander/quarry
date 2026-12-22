<?php

declare(strict_types=1);

namespace Quarry\Platform;

/** The server software Quarry can manage. Anything else is detected but left alone. */
enum Software: string
{
    case Fabric = 'fabric';
    case Quilt = 'quilt';
    case Paper = 'paper';
    case Purpur = 'purpur';
    case Spigot = 'spigot';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return 'mods'|'plugins' */
    public function folder(): string
    {
        return match ($this) {
            self::Fabric, self::Quilt => 'mods',
            self::Paper, self::Purpur, self::Spigot => 'plugins',
        };
    }

    /** Whether each world keeps the difficulty it was made with, whatever server.properties says. */
    public function keepsDifficultyPerWorld(): bool
    {
        return $this === self::Paper || $this === self::Purpur;
    }

    /**
     * The Modrinth loaders whose files run on this software, the closest match first.
     *
     * @return non-empty-list<string>
     */
    public function loaders(): array
    {
        return match ($this) {
            self::Fabric => ['fabric'],
            self::Quilt => ['quilt', 'fabric'],
            self::Paper => ['paper', 'spigot', 'bukkit'],
            self::Purpur => ['purpur', 'paper', 'spigot', 'bukkit'],
            self::Spigot => ['spigot', 'bukkit'],
        };
    }
}
