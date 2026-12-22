<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use Pterodactyl\Models\Server;
use RuntimeException;

/**
 * Reads server files as a stream. The panel's own reader returns the whole file as a string
 * and refuses anything over its editor limit (4 MB), which rules out both long logs and jars.
 */
final class ServerFiles
{
    private const int CHUNK = 262_144;

    /** Give up on a node that sends nothing for this long. */
    private const int TIMEOUT = 20;

    /** The first bytes of a file, or null when there is no such file. */
    public function head(Server $server, string $path, int $bytes): ?string
    {
        $response = $this->open($server, $path);
        if ($response->notFound()) {
            return null;
        }

        $body = $response->throw()->toPsrResponse()->getBody();
        $head = '';
        try {
            while (strlen($head) < $bytes && ! $body->eof()) {
                $head .= $this->read($body, $bytes - strlen($head));
            }
        } finally {
            $body->close();
        }

        return $head;
    }

    /** The SHA-512 of a file that is expected to be exactly $size bytes long. */
    public function sha512(Server $server, string $path, int $size): string
    {
        $body = $this->open($server, $path)->throw()->toPsrResponse()->getBody();
        $hash = hash_init('sha512');
        $read = 0;
        try {
            while (! $body->eof()) {
                $chunk = $this->read($body, self::CHUNK);
                hash_update($hash, $chunk);
                $read += strlen($chunk);
            }
        } finally {
            $body->close();
        }

        // A dropped connection ends the stream early without an error.
        throw_if($read !== $size, RuntimeException::class, "Read {$read} of {$size} bytes.");

        return hash_final($hash);
    }

    private function read(StreamInterface $body, int $length): string
    {
        $chunk = $body->read($length);
        throw_if($chunk === '' && ! $body->eof(), ConnectionException::class, 'The node stopped sending data.');

        return $chunk;
    }

    /** @throws ConnectionException */
    private function open(Server $server, string $path): Response
    {
        return Http::baseUrl($server->node->getConnectionAddress())
            ->withToken($server->node->getDecryptedKey())
            ->connectTimeout(config()->integer('pterodactyl.guzzle.connect_timeout'))
            ->timeout(self::TIMEOUT)
            ->withOptions(['verify' => App::isProduction(), 'stream' => true, 'read_timeout' => self::TIMEOUT])
            ->get("/api/servers/{$server->uuid}/files/contents", ['file' => '/'.ltrim($path, '/')]);
    }
}
