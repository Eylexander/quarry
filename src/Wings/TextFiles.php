<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Pterodactyl\Contracts\Files\ReadsFileContents;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;

/** Reads small files whole. */
final readonly class TextFiles
{
    public function __construct(private ReadsFileContents $contents, private ServerFolder $folder) {}

    /** Null when there is no such file. */
    public function read(Server $server, string $path): ?string
    {
        try {
            return $this->contents->read($server, '/'.$path);
        } catch (DaemonConnectionException $exception) {
            // Wings answers 500 both for a missing file and for one it failed to read.
            $folder = dirname($path);
            throw_if($exception->getStatusCode() === 504 || isset($this->folder->files($server, $folder === '.' ? '' : $folder)[basename($path)]), $exception);

            return null;
        }
    }
}
