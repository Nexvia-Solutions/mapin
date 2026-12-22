<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

/**
 * The HTTP requests the JavaScript extractor read in each script file, for the handler reader to
 * pick from by line.
 */
interface ScriptRequests
{
    /**
     * The requests of a file that reach a route.
     *
     * @return array<int, array{line: int, route: string, verb: ?string, url: ?string}>
     */
    public function in(string $path): array;

    /**
     * The requests of a file whose URL starts with a name the caller fills in (`${apiPrefix}/orders`):
     * `url` is the rest of the path.
     *
     * @return array<int, array{line: int, verb?: ?string, lead: string, url: string, runtime?: int}>
     */
    public function prefixedIn(string $path): array;

    /** The route a URL put together from a caller's value reaches, or null when none or several. */
    public function route(string $url, ?string $verb, int $runtime): ?string;
}
