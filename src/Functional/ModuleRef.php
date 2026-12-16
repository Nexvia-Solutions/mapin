<?php

declare(strict_types=1);

namespace Mapin\Functional;

final class ModuleRef
{
    public function __construct(
        public readonly string $slug,
        public readonly ?string $label = null,
        /** What declared it, as written in the matrix: `middleware` by default, or a host's own name for it (`module-map`, ...). */
        public readonly string $mechanism = 'middleware',
    ) {}
}
