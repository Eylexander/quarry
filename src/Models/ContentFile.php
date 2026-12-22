<?php

declare(strict_types=1);

namespace Quarry\Models;

use Illuminate\Database\Eloquent\Model;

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
 */
final class ContentFile extends Model
{
    /** Not read yet. */
    public const string PENDING = 'pending';

    /** Read, but the source has not been asked about it yet. */
    public const string HASHED = 'hashed';

    public const string KNOWN = 'known';

    /** The source does not have it: a private build, or one from another site. */
    public const string UNKNOWN = 'unknown';

    /** Could not be read. */
    public const string FAILED = 'failed';

    public const string DISABLED_SUFFIX = '.disabled';

    protected $table = 'quarry_files';

    protected $guarded = [];

    protected $casts = ['size' => 'int'];

    public function isEnabled(): bool
    {
        return ! str_ends_with($this->path, self::DISABLED_SUFFIX);
    }

    /** The jar's own name, whether or not it is disabled. */
    public function name(): string
    {
        return basename($this->path, self::DISABLED_SUFFIX);
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'path' => $this->path,
            'name' => $this->name(),
            'enabled' => $this->isEnabled(),
            'size' => $this->size,
            'status' => $this->status,
            'version' => $this->version,
            'project' => $this->project_id === null ? null : [
                'id' => $this->project_id,
                'title' => $this->title ?? $this->name(),
                'icon' => $this->icon_url,
                'url' => 'https://modrinth.com/project/'.$this->project_id,
            ],
        ];
    }
}
