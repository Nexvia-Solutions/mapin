<?php

declare(strict_types=1);

namespace Mapin\Host;

/** A project's mapin.json is there but cannot be used as it is. The message says what to fix. */
final class InvalidProjectConfig extends \RuntimeException {}
