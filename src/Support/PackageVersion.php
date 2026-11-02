<?php

declare(strict_types=1);

namespace Mapin\Support;

use Composer\InstalledVersions;

/**
 * The version of this package as Composer installed it, for the MCP `serverInfo` a client shows.
 * laravel/mcp's own default is "0.0.1", which says nothing about what is running.
 */
final class PackageVersion
{
    public const NAME = 'nexvia-solutions/mapin';

    public static function current(): ?string
    {
        try {
            return self::normalize(InstalledVersions::getPrettyVersion(self::NAME));
        } catch (\OutOfBoundsException) {
            return null;
        }
    }

    /** "v0.2.5" is shown as "0.2.5"; a branch such as "dev-main" is left as it is. */
    public static function normalize(?string $version): ?string
    {
        if ($version === null || $version === '') {
            return null;
        }

        return preg_match('/^v\d/', $version) === 1 ? substr($version, 1) : $version;
    }
}
