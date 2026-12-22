<?php

declare(strict_types=1);

namespace Quarry\Players;

enum PlayerList: string
{
    case Whitelist = 'whitelist';
    case Operators = 'operators';
    case Bans = 'bans';
    case IpBans = 'ip-bans';

    public function file(): string
    {
        return match ($this) {
            self::Whitelist => 'whitelist.json',
            self::Operators => 'ops.json',
            self::Bans => 'banned-players.json',
            self::IpBans => 'banned-ips.json',
        };
    }

    public function hasReasons(): bool
    {
        return $this === self::Bans || $this === self::IpBans;
    }

    public function accepts(string $name): bool
    {
        // Bedrock players have a dot in front of their name.
        return $this === self::IpBans
            ? filter_var($name, FILTER_VALIDATE_IP) !== false
            : preg_match('/^\.?[A-Za-z0-9_]{1,16}$/D', $name) === 1;
    }

    public function addCommand(string $name, ?string $reason): string
    {
        return match ($this) {
            self::Whitelist => "whitelist add {$name}",
            self::Operators => "op {$name}",
            self::Bans => rtrim("ban {$name} {$reason}"),
            self::IpBans => rtrim("ban-ip {$name} {$reason}"),
        };
    }

    public function removeCommand(string $name): string
    {
        return match ($this) {
            self::Whitelist => "whitelist remove {$name}",
            self::Operators => "deop {$name}",
            self::Bans => "pardon {$name}",
            self::IpBans => "pardon-ip {$name}",
        };
    }
}
