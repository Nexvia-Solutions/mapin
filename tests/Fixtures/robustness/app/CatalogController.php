<?php

declare(strict_types=1);

namespace RobustnessFixture;

class CatalogController
{
    public function index(): mixed
    {
        return view('admin::catalog.index');
    }
}
