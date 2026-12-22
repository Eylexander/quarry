<?php

declare(strict_types=1);

namespace Quarry\Players;

use Pterodactyl\Contracts\Files\WritesFileContents;
use Pterodactyl\Models\Server;
use Quarry\Settings\ServerSettings;
use Quarry\Text;
use Quarry\Wings\Console;
use Quarry\Wings\TextFiles;

/**
 * Who may join, who is an operator and who is banned. A running game keeps these lists in memory
 * and has to be told by command; that of a stopped one are files.
 */
final readonly class PlayerLists
{
    public function __construct(
        private TextFiles $files,
        private WritesFileContents $writes,
        private Console $console,
        private ServerSettings $settings,
        private PlayerIds $ids,
    ) {}

    /** @return array<string, list<array{name: string, reason: string|null}>|null> null for a file that is broken */
    public function all(Server $server): array
    {
        $lists = [];
        foreach (PlayerList::cases() as $list) {
            $lists[$list->value] = $this->read($server, $list)?->entries();
        }

        return $lists;
    }

    public function add(Server $server, PlayerList $list, string $name, ?string $reason): void
    {
        $file = $this->intact($server, $list);
        if ($file->find($name) !== null) {
            return;
        }

        if ($this->isRunning($server)) {
            $worked = $this->console->send($server, $list->addCommand($name, $reason), fn (): bool => $this->read($server, $list)?->find($name) !== null);
            abort_unless($worked, 422, Text::get('errors.player_refused', ['name' => $name]));

            return;
        }

        $this->write($server, $list, $file->with($this->entry($server, $list, $name, $reason)));
    }

    public function remove(Server $server, PlayerList $list, string $name): void
    {
        $file = $this->intact($server, $list);
        $name = $file->find($name) ?? abort(404, Text::get('errors.entry_gone'));

        if ($this->isRunning($server)) {
            // The name comes from a file, which can contain anything.
            abort_unless($list->accepts($name), 422, Text::get('errors.player_when_stopped', ['name' => $name]));
            $worked = $this->console->send($server, $list->removeCommand($name), fn (): bool => ($now = $this->read($server, $list)) instanceof ListFile && $now->find($name) === null);
            abort_unless($worked, 422, Text::get('errors.player_not_removed', ['name' => $name]));

            return;
        }

        $this->write($server, $list, $file->without($name));
    }

    private function read(Server $server, PlayerList $list): ?ListFile
    {
        return ListFile::parse($this->files->read($server, $list->file()));
    }

    private function intact(Server $server, PlayerList $list): ListFile
    {
        return $this->read($server, $list) ?? abort(409, Text::get('errors.list_damaged', ['file' => $list->file()]));
    }

    private function write(Server $server, PlayerList $list, ListFile $file): void
    {
        $this->writes->write($server, '/'.$list->file(), (string) $file);
    }

    private function isRunning(Server $server): bool
    {
        $state = $this->console->state($server);
        abort_unless(in_array($state, ['running', 'offline'], true), 409, Text::get('errors.server_between'));

        return $state === 'running';
    }

    /** @return array<string, mixed> */
    private function entry(Server $server, PlayerList $list, string $name, ?string $reason): array
    {
        $settings = $this->settings->read($server);
        $who = $list === PlayerList::IpBans ? ['ip' => $name] : $this->ids->find($server, $name, $settings);

        return match ($list) {
            PlayerList::Whitelist => $who,
            PlayerList::Operators => [...$who, 'level' => (int) ($settings?->get('op-permission-level') ?? 4), 'bypassesPlayerLimit' => false],
            PlayerList::Bans, PlayerList::IpBans => [
                ...$who,
                'created' => now()->utc()->format('Y-m-d H:i:s O'),
                'source' => 'Server',
                'expires' => 'forever',
                'reason' => $reason ?? 'Banned by an operator.',
            ],
        };
    }
}
