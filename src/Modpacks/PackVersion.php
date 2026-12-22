<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

/** A published version of a modpack. */
final readonly class PackVersion
{
    private const array NOT_FOR_SERVERS = ['client_only', 'singleplayer_only'];

    /**
     * @param  list<string>  $loaders
     * @param  list<string>  $minecraft
     */
    private function __construct(
        public string $id,
        public string $projectId,
        public string $number,
        public string $channel,
        public string $published,
        public array $loaders,
        public array $minecraft,
        public string $url,
        public int $size,
        public string $sha512,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromModrinth(array $data): ?self
    {
        $files = $data['files'] ?? [];
        usort($files, fn (array $a, array $b): int => ($b['primary'] ?? false) <=> ($a['primary'] ?? false));
        foreach ($files as $file) {
            if (str_ends_with($file['filename'] ?? '', '.mrpack')
                && parse_url($file['url'] ?? '', PHP_URL_SCHEME) === 'https'
                && parse_url($file['url'], PHP_URL_HOST) === 'cdn.modrinth.com'
                && ($file['size'] ?? 0) > 0
                && preg_match('/^[0-9a-f]{128}$/D', $file['hashes']['sha512'] ?? '') === 1
                && ! in_array($data['environment'] ?? null, self::NOT_FOR_SERVERS, true)) {
                return new self(
                    $data['id'], $data['project_id'], $data['version_number'], $data['version_type'] ?? 'release', $data['date_published'],
                    $data['loaders'] ?? [], $data['game_versions'] ?? [], $file['url'], $file['size'], $file['hashes']['sha512'],
                );
            }
        }

        return null;
    }
}
