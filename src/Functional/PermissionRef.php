<?php

declare(strict_types=1);

namespace Mapin\Functional;

final class PermissionRef
{
    public const SOURCE_CAN = 'can';

    public const SOURCE_SPATIE = 'spatie';

    public const SOURCE_CUSTOM = 'custom';

    /** Read from an array the application declares (DeclaredAccessProvider). */
    public const SOURCE_DECLARED = 'declared';

    /** @param string $source `can`, `spatie`, `declared` or `custom` (anything else a host's own provider reports) */
    public function __construct(
        public readonly string $name,
        public readonly string $source = self::SOURCE_CUSTOM,
        /** What declared it, as written in the matrix: `middleware` by default. */
        public readonly string $mechanism = 'middleware',
        /** What a person reads for it (`Edit products`), when the application says. */
        public readonly ?string $label = null,
        /** The name of the permission it belongs under (`catalog.products` for `catalog.products.edit`), when the application says. */
        public readonly ?string $parent = null,
    ) {}
}
