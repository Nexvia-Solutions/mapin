<?php

declare(strict_types=1);

namespace ConstantsFixture;

final class Roles
{
    public const ADMIN = 'admin';

    public const CLERK = 'clerk';

    public const STAFF = [self::ADMIN, self::CLERK, 'Admin'];

    public const PREFIX = 'loans.';

    public const EDIT = self::PREFIX.'edit';

    public const LEVEL = 3;
}
