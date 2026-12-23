<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Syntax\Node\Node;

/**
 * What a component was given for one prop at one place of the screen: a literal (`label="Save"`,
 * a bare `required`), the caller's expression with the caller's scope (`onClick={save}`), or the
 * caller's children. The expression is never evaluated, only looked at where it is used.
 */
final class Prop
{
    /** @param  Node[]  $children */
    public function __construct(
        public readonly ?string $text = null,
        public readonly ?Node $expr = null,
        public readonly ?Scope $scope = null,
        public readonly array $children = [],
        public readonly bool $isChildren = false,
    ) {}

    public static function literal(string $text): self
    {
        return new self($text);
    }
}
