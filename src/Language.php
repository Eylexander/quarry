<?php

declare(strict_types=1);

namespace Quarry;

use Illuminate\Http\Request;
use Pterodactyl\Models\User;

/** Which of the languages in resources/lang a user gets. */
final class Language
{
    private const string FOLDER = __DIR__.'/../resources/lang';

    /**
     * The panel gives everyone English until told otherwise, so only another language is a choice.
     * Without one, the browser knows best.
     */
    public static function of(Request $request): string
    {
        $languages = array_map(basename(...), glob(self::FOLDER.'/*', GLOB_ONLYDIR) ?: []);
        $user = $request->user();
        if ($user instanceof User && $user->language !== 'en' && in_array($user->language, $languages, true)) {
            return $user->language;
        }

        // The first is for browsers that ask for none of them.
        return $request->getPreferredLanguage(['en', ...array_diff($languages, ['en'])]) ?? 'en';
    }
}
