<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Support\Collection;
use Quarry\Models\ContentFile;
use Quarry\Platform\Platform;
use Quarry\Platform\Software;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\Version;

/** Works out everything that has to change so that the requested versions can run. Used once per plan. */
final class Resolver
{
    /** Modrinth is asked about these one by one, and allows 300 requests a minute. */
    private const int MAX_LOOKUPS = 100;

    /** On Quilt these replace the Fabric library, and the two do not go together. */
    private const array QUILT_STAND_INS = [
        'P7dR8mSH' => 'qvIfYCYJ', // Fabric API => Quilted Fabric API
        'Ha28R6CL' => 'lwVhp9o5', // Fabric Language Kotlin => Quilt Kotlin Libraries
    ];

    /** @var array<string, Version> by project */
    private array $chosen = [];

    /** @var array<string, ContentFile> installed but turned off, by project */
    private array $enable = [];

    /** @var array<string, array{project: string|null, title: string}> */
    private array $missing = [];

    /** @var array<string, array<string, true>> what is needed => the projects that need it */
    private array $neededBy = [];

    private int $lookups = 0;

    /** @param Collection<int, ContentFile> $files what is installed */
    public function __construct(
        private readonly ModrinthSource $source,
        private readonly Platform $platform,
        private readonly Collection $files,
    ) {}

    /**
     * @param  list<Version>  $requested
     * @return array{changes: list<array<string, mixed>>, enable: list<array<string, mixed>>, missing: list<array<string, mixed>>, conflicts: list<array<string, string>>}
     */
    public function plan(array $requested): array
    {
        foreach ($requested as $version) {
            if ($this->installed($version->projectId)?->version_id !== $version->id) {
                $this->chosen[$version->projectId] = $version;
            }
        }

        $roots = array_keys($this->chosen);
        $level = array_values($this->chosen);
        while ($level !== []) {
            $level = $this->follow($level);
        }

        return $this->describe($roots);
    }

    /**
     * Looks at what these versions require.
     *
     * @param  list<Version>  $versions
     * @return list<Version> what has to be installed for them, whose own requirements come next
     */
    private function follow(array $versions): array
    {
        $exact = $this->source->versions(array_values(array_filter(array_merge(...array_map(
            fn (Version $version): array => array_column($version->dependenciesOf('required'), 'version_id'),
            $versions,
        )))));

        $added = [];
        foreach ($versions as $version) {
            foreach ($version->dependenciesOf('required') as $dependency) {
                $asked = $exact[$dependency['version_id']] ?? null;
                $project = $dependency['project_id'] ?? $asked?->projectId;
                if ($project === $version->projectId || $this->hasStandIn($project)) {
                    continue;
                }

                $key = $project ?? 'file:'.$dependency['file_name'];
                $this->neededBy[$key][$version->projectId] = true;
                if (isset($this->chosen[$key]) || isset($this->enable[$key]) || isset($this->missing[$key])) {
                    continue;
                }

                if ($project === null) {
                    $this->missing[$key] = ['project' => null, 'title' => $dependency['file_name'] ?? 'an unnamed file'];

                    continue;
                }

                $found = $this->satisfy($project, $asked?->runsOn($this->platform) ? $asked : null);
                if ($found instanceof Version) {
                    $this->chosen[$project] = $found;
                    $added[] = $found;
                }
            }
        }

        return $added;
    }

    /** @return Version|null what to install for this project, if anything */
    private function satisfy(string $project, ?Version $asked): ?Version
    {
        $installed = $this->installed($project);
        if ($installed instanceof ContentFile) {
            if (! $installed->isEnabled()) {
                $this->enable[$project] = $installed;

                return null;
            }

            // The version asked for is the one the author built against: older ones may not do.
            $current = $installed->release();

            return $asked instanceof Version && $current instanceof Version && $asked->publishedAt() > $current->publishedAt() ? $asked : null;
        }

        $found = $asked ?? $this->best($project);
        if (! $found instanceof Version) {
            $this->missing[$project] = ['project' => $project, 'title' => $project];
        }

        return $found;
    }

    private function best(string $project): ?Version
    {
        abort_if(++$this->lookups > self::MAX_LOOKUPS, 422, 'This needs too many other files to be installed at once.');

        return self::pick($this->source->versionsOf($project, $this->platform) ?? [], $this->platform);
    }

    /** @param list<Version> $versions */
    public static function pick(array $versions, Platform $platform): ?Version
    {
        return Version::newest(Version::mostStable($versions), $platform->software->loaders());
    }

    /** The file of a project, one that is turned on if there are several. */
    private function installed(string $project): ?ContentFile
    {
        $files = $this->files->where('project_id', $project);

        return $files->first(fn (ContentFile $file): bool => $file->isEnabled()) ?? $files->first();
    }

    private function hasStandIn(?string $project): bool
    {
        $standIn = $this->platform->software === Software::Quilt ? self::QUILT_STAND_INS[$project] ?? null : null;

        return $standIn !== null && (isset($this->chosen[$standIn]) || $this->installed($standIn)?->isEnabled() === true);
    }

    /**
     * @param  list<string>  $roots
     * @return array{changes: list<array<string, mixed>>, enable: list<array<string, mixed>>, missing: list<array<string, mixed>>, conflicts: list<array<string, string>>}
     */
    private function describe(array $roots): array
    {
        $projects = $this->source->projects([...array_keys($this->chosen), ...array_filter(array_column($this->missing, 'project'))]);
        $title = fn (string $project): string => $projects[$project]['title'] ?? $this->installed($project)->title ?? $project;
        $neededBy = fn (string $key): array => array_map($title, array_keys($this->neededBy[$key] ?? []));

        return [
            'changes' => array_map(function (string $project) use ($projects, $neededBy): array {
                $version = $this->chosen[$project];
                $installed = $this->installed($project);

                return [
                    'version_id' => $version->id,
                    'version' => $version->number,
                    'channel' => $version->channel,
                    'size' => $version->file['size'],
                    'project' => $projects[$project] ?? ['id' => $project, 'title' => $project, 'icon' => null, 'url' => ModrinthSource::projectUrl($project)],
                    'replaces' => $installed === null ? null : $installed->version ?? $installed->name(),
                    'needed_by' => $neededBy($project),
                ];
            }, $this->inOrder($roots)),
            'enable' => array_values(array_map(fn (ContentFile $file): array => [
                'path' => $file->path, 'title' => $file->title ?? $file->name(), 'needed_by' => $neededBy($file->project_id),
            ], $this->enable)),
            'missing' => array_map(fn (string $key, array $missing): array => [
                'title' => $missing['project'] === null ? $missing['title'] : $title($missing['project']),
                'url' => $missing['project'] === null ? null : ModrinthSource::projectUrl($missing['project']),
                'needed_by' => $neededBy($key),
            ], array_keys($this->missing), $this->missing),
            'conflicts' => array_map(fn (array $pair): array => ['title' => $title($pair[0]), 'with' => $title($pair[1])], $this->conflicts()),
        ];
    }

    /**
     * What is needed comes before what needs it, so that a change that stops halfway leaves
     * unused libraries behind and not mods that fail to load.
     *
     * @param  list<string>  $roots
     * @return list<string>
     */
    private function inOrder(array $roots): array
    {
        $needs = [];
        foreach ($this->neededBy as $needed => $by) {
            foreach (array_keys($by) as $project) {
                $needs[$project][] = $needed;
            }
        }

        $seen = [];
        $order = [];
        $visit = function (string $project) use (&$visit, &$seen, &$order, $needs): void {
            if (isset($seen[$project]) || ! isset($this->chosen[$project])) {
                return;
            }

            $seen[$project] = true;
            array_map($visit, $needs[$project] ?? []);
            $order[] = $project;
        };
        array_map($visit, $roots);

        return $order;
    }

    /** @return list<array{string, string}> pairs of projects of which at least one is new */
    private function conflicts(): array
    {
        $kept = $this->files
            ->filter(fn (ContentFile $file): bool => $file->project_id !== null && ! isset($this->chosen[$file->project_id])
                && ($file->isEnabled() || isset($this->enable[$file->project_id])))
            ->keyBy('project_id')
            ->map(fn (ContentFile $file): ?Version => $file->release())
            ->filter()
            ->all();

        $pairs = [];
        foreach ([[$this->chosen, [...$this->chosen, ...$kept]], [$kept, $this->chosen]] as [$versions, $others]) {
            foreach ($versions as $version) {
                foreach ($version->dependenciesOf('incompatible') as $dependency) {
                    foreach ($others as $other) {
                        if ($dependency['version_id'] === $other->id || ($dependency['version_id'] === null && $dependency['project_id'] === $other->projectId)) {
                            $pairs[] = [$version->projectId, $other->projectId];
                        }
                    }
                }
            }
        }

        return $pairs;
    }
}
