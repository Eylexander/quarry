<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Lang;

/**
 * The texts of the page. Panel 2.0.0 has a way to get those of an extension, but it only works in
 * English: it asks for "fr+en" together, which it then refuses itself.
 */
final class TextController
{
    public function __invoke(): JsonResponse
    {
        $locale = app()->getLocale();
        $texts = fn (string $language): array => (array) Lang::get('ext-quarry::messages', [], $language);

        // English for what is not translated yet.
        return new JsonResponse(['locale' => $locale, 'texts' => array_replace_recursive($texts('en'), $texts($locale))]);
    }
}
