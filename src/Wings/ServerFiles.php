<?php

declare(strict_types=1);

namespace Quarry\Wings;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Quarry\Content\StepFailed;
use RuntimeException;

/**
 * Moves server files as a stream. The panel's own reader returns the whole file as a string
 * and refuses anything over its editor limit (4 MB), which rules out both long logs and jars.
 */
final class ServerFiles
{
    private const int CHUNK = 262_144;

    /** Give up on a node that sends nothing for this long. */
    private const int TIMEOUT = 20;

    /** A job has 80 seconds. */
    private const int COPY_TIMEOUT = 60;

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

    /**
     * Downloads a file into the server through the panel, for nodes that may not do it themselves.
     * Nothing is kept in memory or on the panel's disk.
     *
     * @throws StepFailed
     */
    public function copyFrom(string $url, string $userAgent, Server $server, string $path, int $size, string $sha512): void
    {
        $name = basename($url);
        try {
            $source = Http::withUserAgent($userAgent)
                ->connectTimeout(5)
                ->timeout(self::COPY_TIMEOUT)
                ->withOptions(['stream' => true, 'read_timeout' => self::TIMEOUT, 'allow_redirects' => false])
                ->get($url)->throw()->toPsrResponse()->getBody();
            $body = new HashedStream($source);
            $this->node($server)
                ->timeout(self::COPY_TIMEOUT)
                ->withHeaders(['Content-Length' => (string) $size])
                ->withBody($body, 'application/octet-stream')
                ->withQueryParameters(['file' => '/'.$path])
                ->post("/api/servers/{$server->uuid}/files/write")->throw();
        } catch (ConnectionException|RequestException $exception) {
            throw new StepFailed(rawurldecode($name).' could not be passed on to the machine running this server.', previous: $exception);
        }

        Activity::event('server:file.write')->subject($server)->property('file', $path)->log();
        throw_unless(hash_equals($sha512, $body->digest()), StepFailed::class, rawurldecode($name).' is not the file that was published.');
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
        return $this->node($server)
            ->timeout(self::TIMEOUT)
            ->withOptions(['stream' => true, 'read_timeout' => self::TIMEOUT])
            ->get("/api/servers/{$server->uuid}/files/contents", ['file' => '/'.ltrim($path, '/')]);
    }

    private function node(Server $server): PendingRequest
    {
        return Http::baseUrl($server->node->getConnectionAddress())
            ->withToken($server->node->getDecryptedKey())
            ->connectTimeout(config()->integer('pterodactyl.guzzle.connect_timeout'))
            ->withOptions(['verify' => App::isProduction()]);
    }
}
