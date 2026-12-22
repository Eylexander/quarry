<?php

declare(strict_types=1);

namespace Quarry;

/** What Quarry says, from resources/lang. */
final class Text
{
    /** @param array<string, string|int> $values */
    public static function get(string $key, array $values = []): string
    {
        // Without a panel around it, as in the unit tests, there is nothing to look it up in.
        return app()->bound('translator') ? (string) trans('ext-quarry::'.$key, $values) : $key;
    }
}
