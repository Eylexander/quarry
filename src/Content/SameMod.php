<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Support\Collection;
use Quarry\Models\ContentFile;
use Quarry\Sources\Catalog;

/**
 * Recognises a mod that is installed from one site as the one another site offers, by its title
 * or the name of its file. The sites have no ids in common, and having a mod twice stops the server.
 */
final class SameMod
{
    /** @param Collection<int, ContentFile> $files what is installed */
    public static function find(Collection $files, string $project, ?string $title, ?string $name = null): ?ContentFile
    {
        $source = Catalog::sourceOf($project);
        $title = self::title($title ?? '');
        $stem = self::stem($name ?? '');
        $same = $files->filter(fn (ContentFile $file): bool => $file->project_id !== null
            && Catalog::sourceOf($file->project_id) !== $source
            && (($title !== '' && self::title($file->title ?? '') === $title) || ($stem !== '' && self::stem($file->name()) === $stem)));

        return $same->first(fn (ContentFile $file): bool => $file->isEnabled()) ?? $same->first();
    }

    /**
     * The installed project that meets a requirement.
     *
     * @param  Collection<int, ContentFile>  $files
     * @param  array{project_id: string|null, title: string|null}  $dependency
     */
    public static function meeting(Collection $files, array $dependency): ?string
    {
        $project = $dependency['project_id'];

        return $project === null || $dependency['title'] === null || $files->contains('project_id', $project)
            ? $project
            : self::find($files, $project, $dependency['title'])->project_id ?? $project;
    }

    /** "Cloth Config API (Fabric/Forge)" and "Cloth Config API" are the same. */
    public static function title(string $title): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', '', $title)));
    }

    /** What comes before the version in the name of a file. */
    private static function stem(string $name): string
    {
        return preg_match('/^(.*?)[-_+ ]v?(?:mc)?\d/i', $name, $match) === 1 ? (string) preg_replace('/[^a-z0-9]+/', '', strtolower($match[1])) : '';
    }
}
