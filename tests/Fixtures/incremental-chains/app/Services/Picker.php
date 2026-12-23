<?php

namespace ChainsFixture\Services;

use ChainsFixture\Models\Entry;

class Picker
{
    public function pick(?Entry &$found, int $id): void
    {
        $found = Entry::find($id);
    }
}
