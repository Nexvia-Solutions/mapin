<?php

declare(strict_types=1);

namespace Mapin\Functional;

final class PermissionRef
{
    public const SOURCE_CAN = 'can';

    public const SOURCE_SPATIE = 'spatie';

    public const SOURCE_CUSTOM = 'custom';

    /** @param string $source `can`, `spatie` or `custom` (anything else a host's own provider reports) */
    public function __construct(
        public readonly string $name,
        public readonly string $source = self::SOURCE_CUSTOM,
        /** What declared it, as written in the matrix: `middleware` by default. */
        public readonly string $mechanism = 'middleware',
    ) {}
}
