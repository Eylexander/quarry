<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Quarry\Models\ContentFile;
use Quarry\Platform\Software;
use Quarry\Wings\ServerFiles;
use Quarry\Wings\ServerFolder;
use RuntimeException;
use ZipArchive;

/**
 * Finds where a mod or plugin keeps its settings. A plugin always uses a folder with its own
 * name. A mod can choose, but nearly all name their file or folder after the mod.
 */
final readonly class ConfigFinder
{
    private const int CACHE_SECONDS = 86_400;

    /** A larger jar is judged by its title and file name. */
    private const int MAX_JAR_BYTES = 100_000_000;

    /** Where a jar says what it is called. */
    private const array DESCRIPTIONS = [
        'paper-plugin.yml' => '/^name:\s*["\']?([^"\'#\r\n]+)/m',
        'plugin.yml' => '/^name:\s*["\']?([^"\'#\r\n]+)/m',
        'fabric.mod.json' => '/^\s*(?:\{\s*)?"id"\s*:\s*"([^"]+)"/m',
        'quilt.mod.json' => '/"id"\s*:\s*"([^"]+)"/',
    ];

    public function __construct(private ServerFiles $files, private ServerFolder $folder) {}

    /** @return list<array{path: string, directory: bool}> */
    public function find(Server $server, Software $software, ContentFile $file): array
    {
        $isPlugin = $software->folder() === 'plugins';
        $folder = $isPlugin ? 'plugins' : 'config';
        $own = $this->nameInJar($server, $file);
        $names = $isPlugin && $own !== null ? [$own] : [$own, $file->title, preg_replace('/[-_+ ]v?\d.*$|\.jar$/i', '', $file->name())];
        $wanted = array_filter(array_map($this->plain(...), array_filter($names)));

        $found = [];
        foreach ($this->folder->entries($server, $folder) as $name => $entry) {
            $name = (string) $name;
            if ($isPlugin ? ! $entry['file'] && in_array($this->plain($name), $wanted, true) : $this->startsWithAny($name, $wanted)) {
                $found[] = ['path' => $folder.'/'.$name, 'directory' => ! $entry['file']];
            }
        }

        return $found;
    }

    private function nameInJar(Server $server, ContentFile $file): ?string
    {
        if ($file->size > self::MAX_JAR_BYTES) {
            return null;
        }

        $key = 'quarry:jar-name:'.sha1(implode('|', [$server->uuid, $file->path, $file->size, $file->modified]));
        try {
            return Cache::remember($key, self::CACHE_SECONDS, fn (): string => $this->readName($server, $file)) ?: null;
        } catch (ConnectionException|RequestException|RuntimeException) {
            return null;
        }
    }

    private function readName(Server $server, ContentFile $file): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'quarry');
        try {
            $this->files->copyTo($server, $file->path, $file->size, $path);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                return '';
            }

            foreach (self::DESCRIPTIONS as $entry => $pattern) {
                if (preg_match($pattern, (string) $zip->getFromName($entry, 1_000_000), $match) === 1) {
                    return trim($match[1]);
                }
            }

            return '';
        } finally {
            unlink($path);
        }
    }

    /** Whether the name is one of these, or one of these and more, as in create-client.toml. @param array<string> $wanted */
    private function startsWithAny(string $name, array $wanted): bool
    {
        $start = '';
        foreach (preg_split('/(?<=[-_. ])/', $name) ?: [] as $part) {
            $start .= $part;
            if (in_array($this->plain($start), $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    /** Styled Chat, styled-chat and styledchat are the same. */
    private function plain(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }
}
