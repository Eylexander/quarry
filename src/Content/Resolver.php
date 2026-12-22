<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Support\Collection;
use Quarry\Models\ContentFile;
use Quarry\Platform\Platform;
use Quarry\Platform\Software;
use Quarry\Sources\Catalog;
use Quarry\Sources\Version;
use Quarry\Text;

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

    /** @var array<string, array{project: string|null, title: string, url: string|null}> */
    private array $missing = [];

    /** @var array<string, array{id: string, title: string, icon: string|null, url: string}> by id */
    private array $projects = [];

    /** Whether mods from both sources come together, which may be the same ones. */
    private bool $isMixed = false;

    /** @var array<string, array<string, true>> what is needed => the projects that need it */
    private array $neededBy = [];

    private int $lookups = 0;

    /** @param Collection<int, ContentFile> $files what is installed */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Platform $platform,
        private readonly Collection $files,
    ) {}

    /**
     * @param  list<Version>  $requested
     * @return array{changes: list<array<string, mixed>>, enable: list<array<string, mixed>>, missing: list<array<string, mixed>>, conflicts: list<array<string, string>>}
     */
    public function plan(array $requested): array
    {
        $ids = array_map(fn (Version $version): string => $version->projectId, $requested);
        $this->isMixed = count(array_unique(array_map(Catalog::sourceOf(...), [...$ids, ...$this->files->pluck('project_id')->filter()]))) > 1;
        $this->learn($this->isMixed ? $ids : []);
        foreach ($requested as $version) {
            if ($this->installed($version->projectId, $version)?->version_id !== $version->id) {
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
        $exact = $this->catalog->versions(array_values(array_filter(array_merge(...array_map(
            fn (Version $version): array => array_column($version->dependenciesOf('required'), 'version_id'),
            $versions,
        )))));

        if ($this->isMixed) {
            $this->learn([
                ...array_merge(...array_map(fn (Version $version): array => array_filter(array_column($version->dependenciesOf('required'), 'project_id')), $versions)),
                ...array_values(array_map(fn (Version $version): string => $version->projectId, $exact)),
            ]);
        }

        $added = [];
        foreach ($versions as $version) {
            foreach ($version->dependenciesOf('required') as $dependency) {
                $asked = $exact[$dependency['version_id']] ?? null;
                $project = $dependency['project_id'] ?? $asked?->projectId;
                if ($project === $version->projectId || $this->hasStandIn($project)) {
                    continue;
                }

                $project = $this->sameChosen($project);
                $key = $project ?? 'file:'.$dependency['file_name'];
                $this->neededBy[$key][$version->projectId] = true;
                if (isset($this->chosen[$key]) || isset($this->enable[$key]) || isset($this->missing[$key])) {
                    continue;
                }

                if ($project === null) {
                    $this->missing[$key] = ['project' => null, 'title' => $dependency['file_name'] ?? 'an unnamed file', 'url' => null];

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
        $found = null;
        if (! $installed instanceof ContentFile) {
            $found = $asked ?? $this->best($project);
            // Its file may tell what its title does not.
            $installed = $found instanceof Version ? $this->installed($project, $found) : null;
        }

        if ($installed instanceof ContentFile) {
            if (! $installed->isEnabled()) {
                $this->enable[$project] = $installed;

                return null;
            }

            // The version asked for is the one the author built against: older ones may not do.
            $current = $installed->release();

            return $asked instanceof Version && $current instanceof Version && $asked->publishedAt() > $current->publishedAt() ? $asked : null;
        }

        if ($found?->file === null) {
            $this->missing[$project] = ['project' => $project, 'title' => $project, 'url' => $found?->manualDownload()];

            return null;
        }

        return $found;
    }

    private function best(string $project): ?Version
    {
        abort_if(++$this->lookups > self::MAX_LOOKUPS, 422, Text::get('errors.too_many'));

        return self::pick($this->catalog->versionsOf($project, $this->platform) ?? [], $this->platform);
    }

    /** @param list<Version> $versions */
    public static function pick(array $versions, Platform $platform): ?Version
    {
        return Version::newest(Version::mostStable($versions), $platform->software->loaders());
    }

    /** The file of a project, one that is turned on if there are several, or of the same mod from the other source. */
    private function installed(string $project, ?Version $version = null): ?ContentFile
    {
        $files = $this->files->where('project_id', $project);

        return $files->first(fn (ContentFile $file): bool => $file->isEnabled()) ?? $files->first()
            ?? ($this->isMixed ? SameMod::find($this->files, $project, $this->projects[$project]['title'] ?? null, ($version ?? $this->chosen[$project] ?? null)?->file['name']) : null);
    }

    /** The same mod from the other source, if that is what will be installed. */
    private function sameChosen(?string $project): ?string
    {
        $title = SameMod::title($this->projects[$project]['title'] ?? '');
        if (! $this->isMixed || $title === '' || isset($this->chosen[$project])) {
            return $project;
        }

        foreach ($this->chosen as $other) {
            if (Catalog::sourceOf($other->projectId) !== Catalog::sourceOf($project) && SameMod::title($this->projects[$other->projectId]['title'] ?? '') === $title) {
                return $other->projectId;
            }
        }

        return $project;
    }

    /** @param list<string> $projects */
    private function learn(array $projects): void
    {
        $this->projects += $this->catalog->projects(array_values(array_unique(array_diff($projects, array_keys($this->projects)))));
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
        $this->learn([...array_keys($this->chosen), ...array_filter(array_column($this->missing, 'project'))]);
        $projects = $this->projects;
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
                    'project' => $projects[$project] ?? ['id' => $project, 'title' => $project, 'icon' => null, 'url' => Catalog::projectUrl($project)],
                    'replaces' => $installed === null ? null : $installed->version ?? $installed->name(),
                    'needed_by' => $neededBy($project),
                ];
            }, $this->inOrder($roots)),
            'enable' => array_map(fn (string $project, ContentFile $file): array => [
                'path' => $file->path, 'title' => $file->title ?? $file->name(), 'needed_by' => $neededBy($project),
            ], array_keys($this->enable), $this->enable),
            'missing' => array_map(fn (string $key, array $missing): array => [
                'title' => $missing['project'] === null ? $missing['title'] : $title($missing['project']),
                'url' => $missing['url'] ?? ($missing['project'] === null ? null : $projects[$missing['project']]['url'] ?? Catalog::projectUrl($missing['project'])),
                'blocked' => $missing['url'] !== null,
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
        $replaced = array_filter(array_map(fn (string $project): ?string => $this->installed($project)?->project_id, array_keys($this->chosen)));
        $enabled = array_column($this->enable, 'project_id');
        $kept = $this->files
            ->filter(fn (ContentFile $file): bool => $file->project_id !== null && ! in_array($file->project_id, $replaced, true)
                && ($file->isEnabled() || in_array($file->project_id, $enabled, true)))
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
