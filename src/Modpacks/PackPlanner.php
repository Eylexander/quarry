<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\RequestException;
use Pterodactyl\Models\Server;
use Quarry\Content\SameMod;
use Quarry\Models\ContentFile;
use Quarry\Models\ServerPack;
use Quarry\Platform\Platform;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\Version;
use Quarry\Text;
use Quarry\Wings\ServerFiles;
use Quarry\Wings\ServerFolder;
use Quarry\Wings\ServerTree;
use RuntimeException;

/** Works out what installing a modpack would change on a server. Changes nothing itself. */
final readonly class PackPlanner
{
    private const array NOT_FOR_SERVERS = ['client_only', 'singleplayer_only'];

    public function __construct(private ModrinthSource $source, private ServerFolder $folder, private ServerFiles $files) {}

    /**
     * @param  Collection<int, ContentFile>  $installed
     * @param  list<string>|null  $chosen  paths the user wants although they are optional or left out; null for the usual ones
     * @param  list<string>|null  $keep  installed mods that are not in the pack and stay on; null for the usual ones
     * @return array{view: array<string, mixed>, work: array<string, mixed>} what the user is shown, and what the installer needs
     */
    public function plan(Server $server, Platform $platform, PackVersion $version, Pack $pack, Collection $installed, ?array $chosen, ?array $keep): array
    {
        $project = $this->source->projects([$version->projectId])[$version->projectId] ?? ['id' => $version->projectId, 'title' => $version->number, 'icon' => null, 'url' => ModrinthSource::projectUrl($version->projectId)];
        $current = ServerPack::query()->find($server->uuid);
        $before = $current->files ?? [];
        $isUpdate = $current?->project_id === $version->projectId;
        $tree = new ServerTree($this->folder, $server);

        $known = $this->source->identify(array_values(array_unique(array_column($pack->files, 'sha512'))));
        ['wanted' => $wanted, 'choices' => $choices] = $this->choose($pack, $known, $chosen ?? array_map(strval(...), array_keys($before)));

        $aside = [];
        $downloads = [];
        $record = [];
        $added = $replaced = $kept = [];
        foreach ($wanted as $file) {
            $path = $file['path'];
            $title = $known[$file['sha512']]['title'] ?? basename($path);
            $record[$path] = ['size' => $file['size'], 'sha512' => $file['sha512']];

            $old = $this->versionsOf($installed, $path, $known[$file['sha512']] ?? null);
            if ($old->count() === 1 && $old->first()->sha512 === $file['sha512'] && $old->first()->name() === basename($path)) {
                continue;
            }

            $oldPaths = $old->pluck('path')->all();
            $size = $tree->file($path)['size'] ?? null;
            if ($old->isEmpty() && $size !== null) {
                if ($size === $file['size'] && ($before[$path]['sha512'] ?? null) === $file['sha512']) {
                    continue;
                }

                $oldPaths = [$path];
            }

            // A mod that was turned off stays off.
            $isOff = $old->isNotEmpty() && $old->every(fn (ContentFile $mod): bool => ! $mod->isEnabled());
            $downloads[] = ['path' => $path.($isOff ? ContentFile::DISABLED_SUFFIX : ''), 'url' => $file['url'], 'size' => $file['size'], 'sha512' => $file['sha512']];
            $aside = [...$aside, ...$oldPaths];
            $oldPaths === [] ? $added[] = $title : $replaced[] = $title;
        }

        $overrides = $this->overrides($server, $tree, $pack->overrides, $before, $isUpdate, $record, $aside, $kept);
        ['gone' => $gone, 'kept' => $changed] = $this->leftOver($server, $tree, $installed, array_diff_key($before, $record), $aside);
        $removed = array_values($gone);
        $kept = array_values(array_unique([...$kept, ...$changed]));
        $aside = array_values(array_unique([...$aside, ...array_map(strval(...), array_keys($gone))]));
        $others = $installed->filter(fn (ContentFile $mod): bool => $mod->isEnabled() && ! in_array($mod->path, $aside, true) && ! isset($record[$mod->path]))->values();
        // Mods from elsewhere can break a pack. In an update they were there with it before.
        $staying = $keep === null && $isUpdate ? $others : $this->withNeeded($others, $keep ?? []);
        $off = $others->diff($staying)->pluck('path')->values()->all();
        foreach ($off as $path) {
            abort_if($tree->has($path.ContentFile::DISABLED_SUFFIX), 422, Text::get('errors.pack_twice', ['name' => $path]));
        }

        $work = [
            'pack' => ['project_id' => $version->projectId, 'version_id' => $version->id, 'title' => $project['title'], 'version' => $version->number, 'icon_url' => $project['icon']],
            'archive' => $overrides === [] ? null : ['url' => $version->url, 'size' => $version->size, 'sha512' => $version->sha512],
            'downloads' => $downloads,
            'overrides' => $overrides,
            'aside' => $aside,
            'off' => $off,
            'files' => $record,
        ];

        return ['work' => $work, 'view' => [
            'project' => $project,
            'version' => $version->number,
            'added' => $added,
            'replaced' => $replaced,
            'removed' => $removed,
            // Listed by name, because these are the user's own files that change or do not.
            'overwritten' => array_values(array_intersect(array_column($overrides, 'path'), $aside)),
            'kept' => $kept,
            'config_files' => count($overrides),
            'choices' => $choices,
            'others' => $others->map(fn (ContentFile $mod): array => ['path' => $mod->path, 'title' => $mod->title ?? $mod->name(), 'kept' => ! in_array($mod->path, $off, true)])->all(),
            'download_size' => array_sum(array_column($downloads, 'size')) + ($work['archive']['size'] ?? 0),
            // So that what is installed is what the user saw.
            'fingerprint' => sha1(json_encode($work, JSON_THROW_ON_ERROR)),
        ]];
    }

    /**
     * What removing the pack would change. The work is that of installing a pack with nothing in it.
     *
     * @param  Collection<int, ContentFile>  $installed
     * @return array{view: array<string, mixed>, work: array<string, mixed>}
     */
    public function planRemoval(Server $server, ServerPack $pack, Collection $installed): array
    {
        $files = $pack->files ?? [];
        ['gone' => $gone, 'kept' => $kept] = $this->leftOver($server, new ServerTree($this->folder, $server), $installed, $files, []);

        // A mod that was updated since has another file now, and is still the pack's.
        $missing = array_filter($files, fn (array $file, string|int $path): bool => isset($file['sha512']) && ! isset($gone[$path]), ARRAY_FILTER_USE_BOTH);
        $projects = $missing === [] ? [] : array_column($this->source->identify(array_values(array_unique(array_column($missing, 'sha512')))), 'project_id');
        foreach ($installed->whereIn('project_id', $projects) as $mod) {
            $gone[$mod->path] ??= $mod->title ?? $mod->path;
        }

        $enabled = $installed->filter(fn (ContentFile $mod): bool => $mod->isEnabled())->values();
        $needed = $this->withNeeded($enabled, $enabled->pluck('path')->reject(fn (string $path): bool => isset($gone[$path]))->values()->all())
            ->filter(fn (ContentFile $mod): bool => isset($gone[$mod->path]));
        $gone = array_diff_key($gone, array_flip($needed->pluck('path')->all()));

        $work = [
            'pack' => ['project_id' => null, 'version_id' => null, 'title' => null, 'version' => null, 'icon_url' => null],
            'archive' => null,
            'downloads' => [],
            'overrides' => [],
            'aside' => array_map(strval(...), array_keys($gone)),
            'off' => [],
            'files' => [],
        ];

        return ['work' => $work, 'view' => [
            'project' => ['id' => $pack->project_id, 'title' => $pack->title, 'icon' => $pack->icon_url, 'url' => ModrinthSource::projectUrl((string) $pack->project_id)],
            'version' => $pack->version,
            'removed' => array_values($gone),
            'kept' => array_values(array_diff($kept, array_keys($gone))),
            'needed' => $needed->map(fn (ContentFile $mod): string => $mod->title ?? $mod->name())->values()->all(),
            'download_size' => 0,
            'fingerprint' => sha1(json_encode($work, JSON_THROW_ON_ERROR)),
        ]];
    }

    /**
     * Sorts the files a pack brought and no longer has into those that can go and those that stay.
     *
     * @param  Collection<int, ContentFile>  $installed
     * @param  array<string, array{size: int, sha512?: string, crc?: string}>  $files
     * @param  list<string>  $aside  what is moved away already
     * @return array{gone: array<string, string>, kept: list<string>} titles by path, and paths
     */
    private function leftOver(Server $server, ServerTree $tree, Collection $installed, array $files, array $aside): array
    {
        $gone = [];
        $kept = [];
        foreach ($files as $path => $was) {
            $path = (string) $path;
            $mod = $this->versionsOf($installed, $path, null)->first();
            $now = $mod->path ?? $path;
            if (! $tree->has($now) || in_array($now, $aside, true)) {
                continue;
            }

            // Parts of a world that nobody visited look untouched, but it is broken without them.
            $folder = strstr($path, '/', true);
            if ($folder !== false && $tree->has("{$folder}/level.dat")) {
                $kept[] = "{$folder}/";

                continue;
            }

            $isUntouched = $mod?->sha512 !== null && isset($was['sha512']) ? $mod->sha512 === $was['sha512'] : $this->isSame($server, $tree, $now, $was);
            // The files next to server.properties belong to the server, whoever brought them.
            if ($folder !== false && $isUntouched) {
                $gone[$now] = $mod->title ?? $path;
            } else {
                $kept[] = $now;
            }
        }

        return ['gone' => $gone, 'kept' => array_values(array_unique($kept))];
    }

    /**
     * These mods and the ones among the others that they require.
     *
     * @param  Collection<int, ContentFile>  $others
     * @param  list<string>  $paths
     * @return Collection<int, ContentFile>
     */
    private function withNeeded(Collection $others, array $paths): Collection
    {
        $kept = $others->whereIn('path', $paths);
        do {
            $count = $kept->count();
            $needed = $kept->flatMap(fn (ContentFile $mod): array => array_map(fn (array $dependency): ?string => SameMod::meeting($others, $dependency), $mod->release()?->dependenciesOf('required') ?? []))->filter()->all();
            $kept = $others->filter(fn (ContentFile $mod): bool => $kept->contains($mod) || in_array($mod->project_id, $needed, true));
        } while ($kept->count() > $count);

        return $kept;
    }

    /**
     * Authors often mark every mod as needed on servers, also those that only work for players.
     * So Modrinth is asked about each of them.
     *
     * @param  array<string, array<string, mixed>>  $known  by hash
     * @param  list<string>  $chosen
     * @return array{wanted: list<array{path: string, url: string, size: int, sha512: string, server: string}>, choices: list<array<string, mixed>>}
     */
    private function choose(Pack $pack, array $known, array $chosen): array
    {
        $wanted = [];
        $open = [];
        foreach ($pack->files as $file) {
            if ($file['server'] === 'unsupported') {
                continue;
            }

            $isClientOnly = PackPath::isClientOnly($file['path']) || in_array($known[$file['sha512']]['details']['environment'] ?? null, self::NOT_FOR_SERVERS, true);
            $isClientOnly || $file['server'] === 'optional'
                ? $open[$file['path']] = [...$file, 'reason' => $isClientOnly ? 'client' : 'optional']
                : $wanted[$file['path']] = $file;
        }

        // What a mod for servers requires is needed, whatever it says about itself.
        $check = $wanted;
        while ($check !== []) {
            $needed = array_merge(...array_map(fn (array $file): array => isset($known[$file['sha512']])
                ? array_column(Version::fromModrinth($known[$file['sha512']]['details'])->dependenciesOf('required'), 'project_id')
                : [], array_values($check)));
            $check = array_filter($open, fn (array $file): bool => in_array($known[$file['sha512']]['project_id'] ?? '', $needed, true));
            $wanted += $check;
            $open = array_diff_key($open, $check);
        }

        $choices = [];
        foreach ($open as $path => $file) {
            $isChosen = in_array((string) $path, $chosen, true);
            $choices[] = ['path' => (string) $path, 'title' => $known[$file['sha512']]['title'] ?? basename((string) $path), 'reason' => $file['reason'], 'size' => $file['size'], 'chosen' => $isChosen];
            if ($isChosen) {
                $wanted[$path] = $file;
            }
        }

        return ['wanted' => array_values($wanted), 'choices' => $choices];
    }

    /**
     * Which of the pack's own files to write. In an update, a file that changed since the last
     * version stays as it is. Another pack brings its own: mods rewrite their settings, so what the
     * old pack left often looks changed by the user.
     *
     * @param  array<string, array{entry: string, size: int, crc: string}>  $overrides
     * @param  array<string, array{size: int, sha512?: string, crc?: string}>  $before
     * @param  array<string, array<string, mixed>>  $record
     * @param  list<string>  $aside
     * @param  list<string>  $kept
     * @return list<array{entry: string, path: string, size: int}>
     */
    private function overrides(Server $server, ServerTree $tree, array $overrides, array $before, bool $isUpdate, array &$record, array &$aside, array &$kept): array
    {
        $worlds = [];
        foreach (array_keys($overrides) as $path) {
            if (preg_match('~^([^/]+)/level\.dat$~D', (string) $path, $match) === 1 && $tree->has((string) $path)) {
                $worlds[$match[1]] = true;
                $kept[] = $match[1].'/';
            }
        }

        $write = [];
        foreach ($overrides as $path => $file) {
            $path = (string) $path;
            if (isset($worlds[strstr($path, '/', true) ?: '']) || isset($record[$path])) {
                continue;
            }

            $new = ['size' => $file['size'], 'crc' => $file['crc']];
            $was = $before[$path] ?? null;
            // Also what is not written: otherwise the next version of the pack would take a file
            // the user changed for one it has never seen.
            $record[$path] = $new;
            $target = ! $tree->has($path) && $tree->has($path.ContentFile::DISABLED_SUFFIX) ? $path.ContentFile::DISABLED_SUFFIX : $path;
            if ($tree->has($target)) {
                $isUnchanged = $isUpdate && $was !== null && [$was['size'], $was['crc'] ?? null] === [$new['size'], $new['crc']];
                if ($isUnchanged || $this->isSame($server, $tree, $target, $new)) {
                    continue;
                }

                $isKept = $was !== null && $isUpdate || ! str_contains($path, '/');
                if ($isKept && ($was === null || ! $this->isSame($server, $tree, $target, $was))) {
                    // Changed by the user, or a file of the server itself such as server.properties.
                    $kept[] = $target;

                    continue;
                }

                $aside[] = $target;
            }

            $write[] = ['entry' => $file['entry'], 'path' => $target, 'size' => $file['size']];
        }

        return $write;
    }

    /**
     * The installed files that a file of the pack takes the place of.
     *
     * @param  Collection<int, ContentFile>  $installed
     * @param  array<string, mixed>|null  $known  what Modrinth says about it
     * @return Collection<int, ContentFile>
     */
    private function versionsOf(Collection $installed, string $path, ?array $known): Collection
    {
        $project = $known['project_id'] ?? null;
        $twin = $project === null ? null : SameMod::find($installed, $project, $known['title'], basename($path));

        return $installed->filter(fn (ContentFile $file): bool => $file->path === $path
            || $file->path === $path.ContentFile::DISABLED_SUFFIX
            || ($project !== null && in_array($file->project_id, array_filter([$project, $twin?->project_id]), true) && dirname($file->path) === dirname($path)))->values();
    }

    /** @param array{size: int, sha512?: string, crc?: string} $expected */
    private function isSame(Server $server, ServerTree $tree, string $path, array $expected): bool
    {
        if (($tree->file($path)['size'] ?? null) !== $expected['size']) {
            return false;
        }

        try {
            return isset($expected['crc'])
                ? $this->files->hash($server, $path, $expected['size'], 'crc32b') === $expected['crc']
                : $this->files->hash($server, $path, $expected['size'], 'sha512') === ($expected['sha512'] ?? null);
        } catch (RequestException|RuntimeException) {
            // It changed or went away just now, so it is not what the pack brought.
            return false;
        }
    }
}
