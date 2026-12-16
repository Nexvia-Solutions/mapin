<?php

declare(strict_types=1);

namespace Mapin\Functional;

final class ModuleRef
{
    public function __construct(
        public readonly string $slug,
        public readonly ?string $label = null,
    ) {}
}
