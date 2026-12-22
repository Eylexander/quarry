<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Quarry\Platform\Platform;

/** Everything there is to install. Asks whichever source an id belongs to. */
final readonly class Catalog
{
    public function __construct(private ModrinthSource $modrinth, private CurseForgeSource $curseforge) {}

    public static function sourceOf(string $id): string
    {
        return CurseForgeSource::owns($id) ? CurseForgeSource::ID : ModrinthSource::ID;
    }

    public static function projectUrl(string $id): string
    {
        return CurseForgeSource::owns($id) ? 'https://www.curseforge.com/projects/'.substr($id, 3) : ModrinthSource::projectUrl($id);
    }

    /** @return list<string> the ones that can be searched */
    public function sources(): array
    {
        return [ModrinthSource::ID, ...($this->curseforge->isEnabled() ? [CurseForgeSource::ID] : [])];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function search(string $source, Platform $platform, string $query, string $sort, int $page): array
    {
        return ($source === CurseForgeSource::ID ? $this->curseforge : $this->modrinth)->search($platform, $query, $sort, $page);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, title: string, icon: string|null, url: string}> by id
     */
    public function projects(array $ids): array
    {
        [$curseforge, $modrinth] = $this->split($ids);

        return $this->modrinth->projects($modrinth) + $this->curseforge->projects($curseforge);
    }

    /** @return list<Version>|null what is for this platform, or null when there is no such project */
    public function versionsOf(string $projectId, Platform $platform): ?array
    {
        return (CurseForgeSource::owns($projectId) ? $this->curseforge : $this->modrinth)->versionsOf($projectId, $platform);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Version> by id; unknown ids are left out
     */
    public function versions(array $ids): array
    {
        [$curseforge, $modrinth] = $this->split($ids);

        return $this->modrinth->versions($modrinth) + $this->curseforge->versions($curseforge);
    }

    /**
     * @param  list<string>  $ids
     * @return array{list<string>, list<string>} CurseForge's and Modrinth's
     */
    private function split(array $ids): array
    {
        $curseforge = array_values(array_filter($ids, CurseForgeSource::owns(...)));

        return [$curseforge, array_values(array_diff($ids, $curseforge))];
    }
}
