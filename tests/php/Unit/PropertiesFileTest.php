<?php

declare(strict_types=1);

use Quarry\Settings\PropertiesFile;

require_once __DIR__.'/../autoload.php';

test('values are read as Java reads them', function (string $text, array $values): void {
    expect(PropertiesFile::parse($text)->all())->toBe($values);
})->with([
    'plain' => ["a=1\nb=two words", ['a' => '1', 'b' => 'two words']],
    'other separators' => ["a: 1\nb 2\nc = 3\nd", ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '']],
    'comments and blank lines' => ["#a=1\n  ! b=2\n\n  c=3", ['c' => '3']],
    'escapes' => ['level-type=minecraft\:normal'."\n".'motd=\u00a7aHi\n\tthere \\\\o/', ['level-type' => 'minecraft:normal', 'motd' => "§aHi\n\tthere \\o/"]],
    'an emoji as two escapes' => ['motd=\ud83d\ude00', ['motd' => '😀']],
    'a separator in the key' => ['a\=b=c', ['a=b' => 'c']],
    'a value over several lines' => ["a=one \\\n   two\nb=3", ['a' => 'one two', 'b' => '3']],
    'an escaped backslash at the end is no continuation' => ["a=one\\\\\nb=2", ['a' => 'one\\', 'b' => '2']],
    'Windows line ends' => ["a=1\r\nb=2\r\n", ['a' => '1', 'b' => '2']],
    'trailing spaces belong to the value' => ['a=1  ', ['a' => '1  ']],
    'the last of two wins' => ["a=1\na=2", ['a' => '2']],
    'UTF-8' => ['motd=Olé', ['motd' => 'Olé']],
    'Latin-1' => ["motd=Ol\xe9", ['motd' => 'Olé']],
    'empty' => ['', []],
]);

test('only the lines that change are touched', function (): void {
    $text = "#Minecraft server properties\r\n! mine\r\nmax-players = 20\r\nlevel-type=minecraft\\:normal\r\n\r\nodd\\ key : x\r\nmotd=Ol\xe9\r\n";
    $file = PropertiesFile::parse($text);
    expect((string) $file)->toBe($text);
    $file->set('max-players', '5');
    expect((string) $file)->toBe(str_replace('max-players = 20', 'max-players=5', $text));
});

test('setting a value to what it is changes nothing', function (): void {
    $file = PropertiesFile::parse('a : 1');
    $file->set('a', '1');
    expect((string) $file)->toBe('a : 1');
});

test('what is written reads back the same', function (string $value): void {
    $file = PropertiesFile::parse("a=1\nb=2");
    $file->set('a', $value);
    $again = PropertiesFile::parse((string) $file);
    expect($again->all())->toBe(['a' => $value, 'b' => '2'])
        ->and(mb_check_encoding((string) $file, 'ASCII'))->toBeTrue();
})->with(['', ' leading', 'trailing ', 'a=b:c#d!e', "two\nlines", 'back\\slash', 'ends with \\', '§6Gold 😀 é', "tab\there", "#not a comment\nb=9"]);

test('a value over several lines is replaced as a whole, and of two the one that counts', function (): void {
    $file = PropertiesFile::parse("a=one \\\n  two\nb=2\nb=3");
    $file->set('a', 'x');
    $file->set('b', '4');
    expect((string) $file)->toBe("a=x\nb=2\nb=4");
});

test('a new key goes at the end', function (string $before, string $after): void {
    $file = PropertiesFile::parse($before);
    $file->set('new', '1');
    expect((string) $file)->toBe($after);
})->with([["a=1\n", "a=1\nnew=1\n"], ['a=1', "a=1\nnew=1\n"], ['', "new=1\n"]]);
