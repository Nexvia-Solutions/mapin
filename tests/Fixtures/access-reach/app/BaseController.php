<?php

namespace ReachFixture;

abstract class BaseController
{
    /** @return array<int, mixed> */
    public function getMiddleware(): array
    {
        return [];
    }
}
