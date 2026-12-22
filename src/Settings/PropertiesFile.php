<?php

declare(strict_types=1);

namespace Quarry\Settings;

use Stringable;

/**
 * A Java properties file. Setting a value replaces that line only: comments, order and lines
 * this class would write differently stay as they are.
 */
final class PropertiesFile implements Stringable
{
    private const string SPACE = '[ \t\f]';

    /** @param list<array{text: string, key: string|null, value: string}> $entries a key and its value, or a line without one */
    private function __construct(private array $entries) {}

    public static function parse(string $text): self
    {
        // Minecraft reads UTF-8 and falls back to Latin-1, which older versions write.
        $decode = mb_check_encoding($text, 'UTF-8')
            ? fn (string $part): string => $part
            : fn (string $part): string => mb_convert_encoding($part, 'UTF-8', 'ISO-8859-1');

        $entries = [];
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $text, flags: PREG_SPLIT_NO_EMPTY);
        while ($lines !== []) {
            $raw = array_shift($lines);
            $line = rtrim($raw, "\r\n");
            if (preg_match('/^'.self::SPACE.'*([#!]|$)/D', $line) === 1) {
                $entries[] = ['text' => $raw, 'key' => null, 'value' => ''];

                continue;
            }

            // An odd number of backslashes at the end continues the value on the next line.
            while (preg_match('/(?<!\\\\)(\\\\\\\\)*\\\\$/D', $line) === 1) {
                $next = array_shift($lines) ?? '';
                $raw .= $next;
                $line = substr($line, 0, -1).ltrim(rtrim($next, "\r\n"), " \t\f");
            }

            preg_match('/^'.self::SPACE.'*((?:\\\\.|[^\\\\=: \t\f])*)'.self::SPACE.'*(?:[=:]'.self::SPACE.'*)?(.*)$/sD', $line, $parts);
            $entries[] = ['text' => $raw, 'key' => self::unescape($decode($parts[1])), 'value' => self::unescape($decode($parts[2]))];
        }

        return new self($entries);
    }

    /** @return array<string, string> */
    public function all(): array
    {
        $values = [];
        foreach ($this->entries as $entry) {
            if ($entry['key'] !== null) {
                $values[$entry['key']] = $entry['value'];
            }
        }

        return $values;
    }

    public function get(string $key): ?string
    {
        return $this->all()[$key] ?? null;
    }

    public function set(string $key, string $value): void
    {
        if ($this->get($key) === $value) {
            return;
        }

        $entry = ['text' => self::escape($key, isKey: true).'='.self::escape($value), 'key' => $key, 'value' => $value];

        // Of a key that is there twice, Java uses the last.
        foreach (array_reverse($this->entries, true) as $index => $existing) {
            if ($existing['key'] === $key) {
                $entry['text'] .= self::lineEnd($existing['text']);
                $this->entries[$index] = $entry;

                return;
            }
        }

        $end = self::lineEnd($this->entries[0]['text'] ?? '') ?: "\n";
        $last = array_key_last($this->entries);
        if ($last !== null && self::lineEnd($this->entries[$last]['text']) === '') {
            $this->entries[$last]['text'] .= $end;
        }

        $entry['text'] .= $end;
        $this->entries[] = $entry;
    }

    public function __toString(): string
    {
        return implode('', array_column($this->entries, 'text'));
    }

    private static function lineEnd(string $text): string
    {
        return substr($text, strlen(rtrim($text, "\r\n")));
    }

    private static function unescape(string $text): string
    {
        return preg_replace_callback('/((?:\\\\u[0-9a-fA-F]{4})+)|\\\\(.?)/su', fn (array $match): string => $match[1] !== ''
            ? mb_convert_encoding((string) hex2bin(str_replace('\u', '', $match[1])), 'UTF-8', 'UTF-16BE')
            : (['n' => "\n", 'r' => "\r", 't' => "\t", 'f' => "\f"][$match[2]] ?? $match[2]), $text) ?? $text;
    }

    /** Everything but ASCII is escaped, because that reads the same in every version of Minecraft. */
    private static function escape(string $text, bool $isKey = false): string
    {
        $text = strtr($text, ['\\' => '\\\\', "\n" => '\n', "\r" => '\r', "\t" => '\t', "\f" => '\f', '=' => '\=', ':' => '\:', '#' => '\#', '!' => '\!']);
        $text = preg_replace($isKey ? '/ /' : '/^ /', '\\ ', $text) ?? $text;

        return preg_replace_callback('/[^\x20-\x7e]/u', fn (array $match): string => '\u'.implode('\u', str_split(bin2hex(mb_convert_encoding($match[0], 'UTF-16BE', 'UTF-8')), 4)), $text) ?? $text;
    }
}
