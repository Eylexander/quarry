<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Models\Server;

/** Gives a running game commands and finds out whether it did as told. */
final readonly class Console
{
    private const int CHECKS = 10;

    private const int CHECK_EVERY_MS = 400;

    public function __construct(private ReadsServerState $states, private SendsServerCommands $commands) {}

    /** What the server does right now: the panel would otherwise answer with up to 20 seconds old news. */
    public function state(Server $server): string
    {
        Cache::forget("resources:{$server->uuid}");

        return $this->states->read($server)->state;
    }

    /** For a command whose effect cannot be seen. */
    public function tell(Server $server, string $command): void
    {
        $this->commands->send($server, $command);
    }

    /**
     * The game does not answer commands, so look for the effect.
     *
     * @param  Closure(): bool  $worked
     */
    public function send(Server $server, string $command, Closure $worked): bool
    {
        $this->tell($server, $command);
        for ($check = 0; $check < self::CHECKS; $check++) {
            Sleep::for(self::CHECK_EVERY_MS)->milliseconds();
            if ($worked()) {
                return true;
            }
        }

        return false;
    }
}
