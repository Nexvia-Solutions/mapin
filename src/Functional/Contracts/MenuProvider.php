<?php

declare(strict_types=1);

namespace Mapin\Functional\Contracts;

use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Functional\MenuEntry;

/**
 * Where the host application tells Mapin what its navigation menu looks like (SPEC.md section 4.3).
 * Mapin ships no default: a menu can live in a Blade partial, a config array, a database table or
 * a JS file, and guessing which would produce a menu that looks real and is not.
 *
 * An implementation returns the menu as a tree and must not run the application's business logic
 * to do it (SPEC.md section 13, "Never" 3): reading a file, or a config array, is fine; a query
 * against the host database is not. Whatever it cannot read without running the application
 * (a menu that depends on who is logged in, for instance) it either returns in full - every
 * possible entry - or leaves out; it never invents.
 */
interface MenuProvider
{
    /** @return MenuEntry[] the top-level entries, in the order the user sees them */
    public function menu(ExtractionContext $ctx): array;
}
