<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

final class ModrinthSource
{
    public const string ID = 'modrinth';

    /** Modrinth asks for a name it can recognise. It gets no user, server or panel details. */
    private const string USER_AGENT = 'quarry-pterodactyl/0.1.0';

    private const int BATCH = 100;

    /**
     * Finds out which published versions these files are.
     *
     * @param  list<string>  $hashes  SHA-512
     * @return array<string, array{project_id: string, version_id: string, version: string, title: string|null, icon_url: string|null}> by hash; files Modrinth does not have are left out
     *
     * @throws ConnectionException|RequestException
     */
    public function identify(array $hashes): array
    {
        $versions = [];
        foreach (array_chunk($hashes, self::BATCH) as $batch) {
            $versions += $this->request()->post('/version_files', ['hashes' => $batch, 'algorithm' => 'sha512'])->throw()->json();
        }

        $projects = [];
        foreach (array_chunk(array_values(array_unique(array_column($versions, 'project_id'))), self::BATCH) as $batch) {
            foreach ($this->request()->get('/projects', ['ids' => json_encode($batch, JSON_THROW_ON_ERROR)])->throw()->json() as $project) {
                $projects[$project['id']] = $project;
            }
        }

        return array_map(fn (array $version): array => [
            'project_id' => $version['project_id'],
            'version_id' => $version['id'],
            'version' => $version['version_number'],
            'title' => $projects[$version['project_id']]['title'] ?? null,
            'icon_url' => $projects[$version['project_id']]['icon_url'] ?? null,
        ], $versions);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://api.modrinth.com/v2')
            ->withUserAgent(self::USER_AGENT)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15);
    }
}
