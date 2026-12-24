<?php

namespace DocTemplates\Boxes;

use DocTemplates\Things\TPick;
use DocTemplates\Things\TValue;

/**
 * A generic box. Its template TValue has the name of a class it imports: inside the box the
 * template wins.
 *
 * @template TKey of array-key
 *
 * @template-covariant TValue
 */
class Box
{
    /** @var TValue */
    public $current;

    /** @return TValue|null */
    public function first()
    {
        return null;
    }

    /**
     * @template TPick
     *
     * @param  TPick  $default
     * @return TPick
     */
    public function pick($default)
    {
        return $default;
    }

    /** The template TPick is pick()'s own: here TPick is the class. */
    public function make(): TPick
    {
        return new TPick;
    }

    /** @return TPick */
    public function made()
    {
        return new TPick;
    }

    /**
     * @template TCarry
     *
     * @param  TCarry  $initial
     * @return TCarry
     */
    public function reduce(callable $callback, $initial = null)
    {
        return $initial;
    }

    /** @param  list<mixed>  $items */
    public function each(array $items): void
    {
        foreach ($items as $item) {
            /** @var TValue $item */
            $item->ping(); // inline var
        }
    }
}
