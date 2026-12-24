<?php

declare(strict_types=1);

namespace Mapin\Store;

/**
 * What the extractor keeps that a graph built by an older Mapin does not have, and what an answer
 * misses without it. The schema does not change for these (Schema::CURRENT_VERSION stays), so an old
 * graph keeps answering as it did; only a full build writes the list to `meta`, because an
 * incremental one re-reads only the files that changed and leaves the rest as they were.
 */
final class BuildFeatures
{
    public const META_KEY = 'full_build_features';

    /** Feature => [what the graph keeps for it, what an answer goes without until it does]. */
    public const ALL = [
        'table_writes' => [
            'the columns of a DB::table() write and the database connection of a query and of a model',
            'the screens that see a DB::table() write through the model of that table, and the line between a table on one connection and its namesake on another',
        ],
        'pivots' => [
            'the pivot table of a many-to-many and the columns a pivot write names',
            'the group of the rows that join two models, with the screens that load their relation',
        ],
    ];

    /**
     * The features the graph lacks, all of them when no full build of this version ran on it.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function missing(?string $stored): array
    {
        $have = json_decode((string) $stored, true);
        $have = is_array($have) ? array_filter($have, 'is_string') : [];

        return array_diff_key(self::ALL, array_flip($have));
    }

    /** What to tell whoever reads an answer from a graph that lacks some features; null when it has them all. */
    public static function advice(?string $stored): ?string
    {
        $missing = self::missing($stored);
        if ($missing === []) {
            return null;
        }

        return 'This graph was built before Mapin kept '.implode('; ', array_column($missing, 0)).'. Run mapin:build --full: '
            .'until then this answer goes without '.implode('; nor ', array_column($missing, 1)).'.';
    }

    /** The list a full build writes to `meta`. */
    public static function stored(): string
    {
        return (string) json_encode(array_keys(self::ALL));
    }
}
