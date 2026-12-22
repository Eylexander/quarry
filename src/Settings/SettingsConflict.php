<?php

declare(strict_types=1);

namespace Quarry\Settings;

use Quarry\Text;
use RuntimeException;

/** Someone else changed the same settings since the user opened the form. */
final class SettingsConflict extends RuntimeException
{
    /** @param list<array{key: string, value: string}> $conflicts what the values are now */
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct(Text::get('errors.settings_conflict'));
    }
}
