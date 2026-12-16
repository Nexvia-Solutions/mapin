<?php

declare(strict_types=1);

namespace FunctionalFixture;

class HealthController
{
    public function __invoke(): mixed
    {
        return response()->json(['ok' => true]);
    }
}
