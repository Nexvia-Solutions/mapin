<?php

declare(strict_types=1);

namespace Mapin\Graph;

/**
 * A route URI with every parameter written `{}`: `admin/books/{book}/cover` and a call to
 * `/admin/books/${id}/cover` have the same shape. A form's `url(...)` and a JS call's template
 * literal are matched to routes this way. An Express parameter (`/books/:id`, `:id?`,
 * `:id(\\d+)`) is one too, when it starts a segment.
 */
final class RouteShape
{
    public static function of(string $uri): string
    {
        $shape = (string) preg_replace('/\{[^}]*\}/', '{}', trim($uri, '/'));

        return (string) preg_replace('#(^|/):[A-Za-z_$][\w$]*(?:\([^)]*\))?\??#', '$1{}', $shape);
    }
}
