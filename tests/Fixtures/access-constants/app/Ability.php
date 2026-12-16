<?php

declare(strict_types=1);

namespace ConstantsFixture;

enum Ability: string
{
    case Export = 'books.export';
    case Archive = 'books.archive';
}
