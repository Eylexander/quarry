<?php

declare(strict_types=1);

use Illuminate\Support\Arr;

define('LANGUAGES', getenv('QUARRY_DIR').'/quarry/resources/lang');

/** @return array<string, string> */
function textsOf(string $language, string $group): array
{
    return Arr::dot(require LANGUAGES."/{$language}/{$group}.php");
}

dataset('translations', function (): iterable {
    foreach (glob(LANGUAGES.'/*', GLOB_ONLYDIR) ?: [] as $directory) {
        foreach (basename($directory) === 'en' ? [] : ['messages', 'errors', 'settings'] as $group) {
            yield basename($directory)." {$group}" => [basename($directory), $group];
        }
    }
});

test('a translation has every text, with the same words filled in', function (string $language, string $group): void {
    // As the panel does it for its pages, so that punctuation next to a word is noticed.
    $words = function (string $text): array {
        preg_match_all('/:([\w.-]+\w)([^\w:]?|$)/m', $text, $found);
        sort($found[1]);

        return array_values(array_unique($found[1]));
    };
    $english = textsOf('en', $group);
    $translated = textsOf($language, $group);
    expect(array_keys($translated))->toBe(array_keys($english));
    foreach ($english as $key => $text) {
        expect($words($translated[$key]))->toBe($words($text), "{$group}.{$key}");
    }
})->with('translations');
