<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;

/** Lists one folder of a server. */
final readonly class ServerFolder
{
    public function __construct(private ListsDirectories $directories) {}

    /** @return array<string, array{size: int, modified: string}> by name; empty when there is no such folder */
    public function files(Server $server, string $folder): array
    {
        return array_map(
            fn (array $entry): array => ['size' => $entry['size'], 'modified' => $entry['modified']],
            array_filter($this->entries($server, $folder), fn (array $entry): bool => $entry['file']),
        );
    }

    /** @return array<string, array{size: int, modified: string, file: bool}> the files and folders in it, by name */
    public function entries(Server $server, string $folder): array
    {
        try {
            $entries = $this->directories->list($server, '/'.$folder);
        } catch (DaemonConnectionException $exception) {
            // Wings answers 500 both for a folder that does not exist, as on a server that
            // never started, and for one it failed to read. Only the first is an empty list.
            throw_if($exception->getStatusCode() === 504 || $this->exists($server, $folder), $exception);

            return [];
        }

        $found = [];
        foreach ($entries as $entry) {
            if (isset($entry['name'])) {
                $found[$entry['name']] = ['size' => $entry['size'] ?? 0, 'modified' => $entry['modified'] ?? '', 'file' => $entry['file'] ?? false];
            }
        }

        return $found;
    }

    private function exists(Server $server, string $folder): bool
    {
        $parent = '';
        foreach (explode('/', $folder) as $name) {
            if (! in_array($name, array_column($this->directories->list($server, '/'.$parent), 'name'), true)) {
                return false;
            }

            $parent = ltrim($parent.'/'.$name, '/');
        }

        return true;
    }
}
