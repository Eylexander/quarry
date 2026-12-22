<?php

declare(strict_types=1);

namespace Quarry\Models;

use Illuminate\Database\Eloquent\Model;
use Quarry\Sources\Catalog;
use Quarry\Sources\Version;

/**
 * A jar on a server, with what is known about its contents.
 *
 * @property string $server_uuid
 * @property string $path_hash
 * @property string $path
 * @property int $size
 * @property string $modified
 * @property string $status
 * @property string|null $sha512
 * @property string|null $source
 * @property string|null $project_id
 * @property string|null $version_id
 * @property string|null $title
 * @property string|null $version
 * @property string|null $icon_url
 * @property array<string, mixed>|null $details the published version, as Version::toArray() gives it
 */
final class ContentFile extends Model
{
    /** Not read yet. */
    public const string PENDING = 'pending';

    /** Read, but the source has not been asked about it yet. */
    public const string HASHED = 'hashed';

    /** Not on Modrinth, and CurseForge has not been asked yet. */
    public const string UNLISTED = 'unlisted';

    public const string KNOWN = 'known';

    /** No source has it: a private build, or one from another site. The source names CurseForge if it was asked. */
    public const string UNKNOWN = 'unknown';

    /** Could not be read. */
    public const string FAILED = 'failed';

    public const string DISABLED_SUFFIX = '.disabled';

    protected $table = 'quarry_files';

    protected $guarded = [];

    protected $casts = ['size' => 'int', 'details' => 'array'];

    public function isEnabled(): bool
    {
        return ! str_ends_with($this->path, self::DISABLED_SUFFIX);
    }

    /** The jar's own name, whether or not it is disabled. */
    public function name(): string
    {
        return basename($this->path, self::DISABLED_SUFFIX);
    }

    /** Whether the scan has not reached this file yet. */
    public function isWaiting(): bool
    {
        return in_array($this->status, [self::PENDING, self::HASHED, self::UNLISTED], true);
    }

    public function release(): ?Version
    {
        return $this->details === null ? null : Version::fromModrinth($this->details);
    }

    /**
     * @param  list<string>  $neededBy  titles
     * @return array<string, mixed>
     */
    public function payload(array $neededBy): array
    {
        return [
            'path' => $this->path,
            'name' => $this->name(),
            'enabled' => $this->isEnabled(),
            'size' => $this->size,
            'status' => $this->status === self::UNLISTED ? self::HASHED : $this->status,
            'version' => $this->version,
            'version_id' => $this->version_id,
            'needed_by' => $neededBy,
            'project' => $this->project_id === null ? null : [
                'id' => $this->project_id,
                'title' => $this->title ?? $this->name(),
                'icon' => $this->icon_url,
                'url' => $this->details['page'] ?? Catalog::projectUrl($this->project_id),
            ],
        ];
    }
}
