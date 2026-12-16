<?php

namespace TraitsFixture\Concerns;

trait StampsShelves
{
    protected function stampShelf(): void
    {
        $this->authorize('shelves.stamp');
    }
}
