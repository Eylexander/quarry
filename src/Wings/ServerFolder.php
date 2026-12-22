<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;

/** Lists the files of one folder in the root of a server. */
final readonly class ServerFolder
{
    public function __construct(private ListsDirectories $directories) {}

    /** @return array<string, array{size: int, modified: string}> by name; empty when there is no such folder */
    public function files(Server $server, string $folder): array
    {
        try {
            $entries = $this->directories->list($server, '/'.$folder);
        } catch (DaemonConnectionException $exception) {
            // Wings answers 500 both for a folder that does not exist, as on a server that
            // never started, and for one it failed to read. Only the first is an empty list.
            throw_if($exception->getStatusCode() === 504 || $this->exists($server, $folder), $exception);

            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if (($entry['file'] ?? false) && isset($entry['name'])) {
                $files[$entry['name']] = ['size' => $entry['size'] ?? 0, 'modified' => $entry['modified'] ?? ''];
            }
        }

        return $files;
    }

    private function exists(Server $server, string $folder): bool
    {
        return in_array($folder, array_column($this->directories->list($server, '/'), 'name'), true);
    }
}
