<?php

declare(strict_types=1);

namespace Mapin\Functional\Translation;

/** Looks a translation key up in the host's language files. */
interface Translations
{
    /** The locale used when none is asked for. */
    public function locale(): string;

    /** The text for `$key`, or null when the host has none (a key it cannot find is never invented). */
    public function get(string $key, ?string $locale = null): ?string;
}
