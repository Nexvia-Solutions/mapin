<?php

declare(strict_types=1);

namespace AccessFixture;

abstract class BaseDeskController
{
    public function __construct()
    {
        $this->middleware('desk.open')->only('renew');
    }
}
