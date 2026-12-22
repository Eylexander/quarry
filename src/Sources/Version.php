<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Carbon\CarbonImmutable;
use Quarry\Platform\Platform;
use Quarry\Platform\Software;

/**
 * A published version of a mod or plugin.
 *
 * @phpstan-type Dependency array{project_id: string|null, version_id: string|null, file_name: string|null, dependency_type: string, title: string|null}
 */
final readonly class Version
{
    /** From the most to the least stable. */
    public const array CHANNELS = ['release', 'beta', 'alpha'];

    /** Where files may come from => the hash that is known for them. */
    private const array FILE_HOSTS = ['cdn.modrinth.com' => 'sha512', 'mediafilez.forgecdn.net' => 'sha1'];

    private const array NOT_FOR_SERVERS = ['client_only', 'singleplayer_only'];

    /** Builds of one version for several loaders are published minutes apart. */
    private const int SAME_RELEASE_SECONDS = 86_400;

    /**
     * @param  list<string>  $loaders
     * @param  list<string>  $minecraft
     * @param  list<Dependency>  $dependencies
     * @param  array{name: string, url: string, size: int, algorithm: string, hash: string}|null  $file  null when there is none that is safe to install
     * @param  string|null  $page  the project's page on CurseForge
     */
    private function __construct(
        public string $id,
        public string $projectId,
        public string $number,
        public string $channel,
        public string $published,
        public array $loaders,
        public array $minecraft,
        public ?string $environment,
        public array $dependencies,
        public ?array $file,
        public ?string $page,
    ) {}

    /** @param array<string, mixed> $data as Modrinth sends it, or from toArray() */
    public static function fromModrinth(array $data): self
    {
        return new self(
            $data['id'],
            $data['project_id'],
            $data['version_number'],
            $data['version_type'] ?? 'release',
            $data['date_published'],
            $data['loaders'] ?? [],
            $data['game_versions'] ?? [],
            $data['environment'] ?? null,
            array_map(fn (array $dependency): array => [
                'project_id' => $dependency['project_id'] ?? null,
                'version_id' => $dependency['version_id'] ?? null,
                'file_name' => $dependency['file_name'] ?? null,
                'dependency_type' => $dependency['dependency_type'],
                'title' => $dependency['title'] ?? null,
            ], $data['dependencies'] ?? []),
            self::chooseFile($data['files'] ?? []),
            $data['page'] ?? null,
        );
    }

    /**
     * The newest version. Of builds published together, the one for the closest loader.
     *
     * @param  list<self>  $versions
     * @param  list<string>  $loaders  the closest first
     */
    public static function newest(array $versions, array $loaders): ?self
    {
        if ($versions === []) {
            return null;
        }

        $latest = max(array_map(fn (self $version): int => $version->publishedAt(), $versions));
        $together = array_filter($versions, fn (self $version): bool => $latest - $version->publishedAt() < self::SAME_RELEASE_SECONDS);
        usort($together, fn (self $a, self $b): int => [$a->distance($loaders), $b->publishedAt()] <=> [$b->distance($loaders), $a->publishedAt()]);

        return $together[0];
    }

    /**
     * Only the versions of the most stable channel there is.
     *
     * @param  list<self>  $versions
     * @return list<self>
     */
    public static function mostStable(array $versions): array
    {
        foreach (self::CHANNELS as $channel) {
            $found = array_values(array_filter($versions, fn (self $version): bool => $version->channel === $channel));
            if ($found !== []) {
                return $found;
            }
        }

        return [];
    }

    /** Whether it can be installed here. */
    public function runsOn(Platform $platform): bool
    {
        return $this->file !== null && $this->suits($platform);
    }

    /** Whether it would run here, even if it has to be downloaded by hand. */
    public function suits(Platform $platform): bool
    {
        return $platform->software instanceof Software
            && ! in_array($this->environment, self::NOT_FOR_SERVERS, true)
            && array_intersect($platform->software->loaders(), $this->loaders) !== []
            && in_array($platform->minecraft, $this->minecraft, true);
    }

    /** The page to download it from, if its author does not let other programs do that. */
    public function manualDownload(): ?string
    {
        return $this->file === null && $this->page !== null ? $this->page.'/files/'.substr($this->id, 3) : null;
    }

    public function publishedAt(): int
    {
        return CarbonImmutable::parse($this->published)->getTimestamp();
    }

    /** @return list<Dependency> */
    public function dependenciesOf(string $type): array
    {
        return array_values(array_filter($this->dependencies, fn (array $dependency): bool => $dependency['dependency_type'] === $type));
    }

    /** @return array<string, mixed> in Modrinth's format, without what Quarry does not use */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->projectId,
            'version_number' => $this->number,
            'version_type' => $this->channel,
            'date_published' => $this->published,
            'loaders' => $this->loaders,
            'game_versions' => $this->minecraft,
            'environment' => $this->environment,
            'dependencies' => $this->dependencies,
            'files' => $this->file === null ? [] : [[
                'filename' => $this->file['name'],
                'url' => $this->file['url'],
                'size' => $this->file['size'],
                'primary' => true,
                'hashes' => [$this->file['algorithm'] => $this->file['hash']],
            ]],
            'page' => $this->page,
        ];
    }

    /** @param list<string> $loaders */
    private function distance(array $loaders): int
    {
        $matches = array_keys(array_intersect($loaders, $this->loaders));

        return $matches === [] ? count($loaders) : min($matches);
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @return array{name: string, url: string, size: int, algorithm: string, hash: string}|null
     */
    private static function chooseFile(array $files): ?array
    {
        usort($files, fn (array $a, array $b): int => ($b['primary'] ?? false) <=> ($a['primary'] ?? false));
        foreach ($files as $file) {
            $name = $file['filename'] ?? '';
            $url = $file['url'] ?? '';
            $algorithm = self::FILE_HOSTS[parse_url($url, PHP_URL_HOST)] ?? 'sha512';
            $hash = $file['hashes'][$algorithm] ?? '';
            $size = $file['size'] ?? 0;
            // Sources and other extras have a type; the file to install has none.
            if (($file['file_type'] ?? null) === null
                && self::isSafeName($name)
                && parse_url($url, PHP_URL_SCHEME) === 'https'
                && isset(self::FILE_HOSTS[parse_url($url, PHP_URL_HOST)])
                && $size > 0
                && preg_match($algorithm === 'sha1' ? '/^[0-9a-f]{40}$/D' : '/^[0-9a-f]{128}$/D', $hash) === 1) {
                return ['name' => $name, 'url' => $url, 'size' => $size, 'algorithm' => $algorithm, 'hash' => $hash];
            }
        }

        return null;
    }

    /** The name becomes a file on the server, so it must stay inside its folder. */
    private static function isSafeName(string $name): bool
    {
        return strlen($name) <= 200 && preg_match('/^[^.\/\\\\\x00-\x1f\x7f][^\/\\\\\x00-\x1f\x7f]*\.jar$/D', $name) === 1;
    }
}
