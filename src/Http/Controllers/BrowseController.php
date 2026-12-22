<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Pterodactyl\Models\Server;
use Quarry\Platform\PlatformDetector;
use Quarry\Sources\Catalog;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\Version;

final readonly class BrowseController
{
    public function __construct(private PlatformDetector $detector, private Catalog $catalog) {}

    public function search(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate([
            'source' => ['nullable', Rule::in($this->catalog->sources())],
            'query' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(ModrinthSource::SORTS)],
            'page' => ['nullable', 'integer', 'between:1,500'],
        ]);
        $page = (int) ($input['page'] ?? 1);

        return new JsonResponse([
            ...$this->catalog->search($input['source'] ?? ModrinthSource::ID, $this->detector->known($server), trim($input['query'] ?? ''), $input['sort'] ?? 'relevance', $page),
            'page' => $page,
            'per_page' => ModrinthSource::PER_PAGE,
        ]);
    }

    public function versions(Request $request, Server $server, string $project): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $versions = $this->catalog->versionsOf($project, $this->detector->known($server));
        abort_if($versions === null, 404);
        $versions = array_filter($versions, fn (Version $version): bool => $version->file !== null);
        usort($versions, fn (Version $a, Version $b): int => $b->publishedAt() <=> $a->publishedAt());

        return new JsonResponse(array_map(fn (Version $version): array => [
            'id' => $version->id,
            'version' => $version->number,
            'channel' => $version->channel,
            'published' => $version->published,
        ], $versions));
    }
}
