<?php

namespace DocTemplates\Http;

use DocTemplates\Boxes\Box;
use DocTemplates\Things\TPick;

class BoxController
{
    public function show(Box $box)
    {
        $box->first()->ping(); // first
        $box->current->ping(); // current
        $box->pick(new TPick)->ping(); // pick
        $box->made()->ping(); // made
        $box->reduce(fn ($carry) => $carry, 0)->ping(); // reduce
        ($box->first() ?? new TPick)->ping(); // coalesce
    }
}
