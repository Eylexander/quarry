<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Pterodactyl\Models\Server;

/** Answers which files a server has, listing only folders that exist and each of them once. */
final class ServerTree
{
    /** @var array<string, array<string, array{size: int, modified: string, file: bool}>> */
    private array $folders = [];

    public function __construct(private readonly ServerFolder $folder, private readonly Server $server) {}

    /** @return array{size: int, modified: string}|null null when there is no such file */
    public function file(string $path): ?array
    {
        $entry = $this->entry($path);

        return $entry !== null && $entry['file'] ? ['size' => $entry['size'], 'modified' => $entry['modified']] : null;
    }

    public function has(string $path): bool
    {
        return $this->entry($path) !== null;
    }

    /** @return array{size: int, modified: string, file: bool}|null */
    private function entry(string $path): ?array
    {
        $folder = dirname($path);

        return $this->list($folder === '.' ? '' : $folder)[basename($path)] ?? null;
    }

    /** @return array<string, array{size: int, modified: string, file: bool}> */
    private function list(string $folder): array
    {
        return $this->folders[$folder] ??= $folder === '' || ($this->entry($folder)['file'] ?? true) === false
            ? $this->folder->entries($this->server, $folder)
            : [];
    }
}
