<?php

declare(strict_types=1);

namespace Quarry\Players;

use stdClass;
use Stringable;

/** One of the game's lists. Entries keep every field, also those Quarry does not know. */
final readonly class ListFile implements Stringable
{
    /** @param list<stdClass> $entries */
    private function __construct(private array $entries) {}

    /** Null when this is not such a list. */
    public static function parse(?string $text): ?self
    {
        if ($text === null || trim($text) === '') {
            return new self([]);
        }

        $entries = json_decode($text);

        return is_array($entries) && array_filter($entries, fn (mixed $entry): bool => ! $entry instanceof stdClass) === [] ? new self($entries) : null;
    }

    /** @return list<array{name: string, reason: string|null}> */
    public function entries(): array
    {
        return array_map(fn (stdClass $entry): array => ['name' => self::nameOf($entry), 'reason' => isset($entry->reason) ? (string) $entry->reason : null], $this->entries);
    }

    /** The name as it is written in the list. */
    public function find(string $name): ?string
    {
        foreach ($this->entries as $entry) {
            if (strcasecmp(self::nameOf($entry), $name) === 0) {
                return self::nameOf($entry);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    public function with(array $entry): self
    {
        return new self([...$this->entries, (object) $entry]);
    }

    public function without(string $name): self
    {
        return new self(array_values(array_filter($this->entries, fn (stdClass $entry): bool => strcasecmp(self::nameOf($entry), $name) !== 0)));
    }

    public function __toString(): string
    {
        $json = json_encode($this->entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        // The game indents by two spaces.
        return preg_replace_callback('/^ +/m', fn (array $indent): string => substr($indent[0], intdiv(strlen($indent[0]), 2)), $json) ?? $json;
    }

    private static function nameOf(stdClass $entry): string
    {
        return (string) ($entry->name ?? $entry->ip ?? $entry->uuid ?? '');
    }
}
