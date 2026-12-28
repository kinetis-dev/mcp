<?php

declare(strict_types=1);

use Kinetis\Runtime\HttpStartup;

require dirname(__DIR__) . '/vendor/autoload.php';

// The conformance fixture: its parent directory is the application root,
// with kinetis/mcp installed from this monorepo beside the fixture classes.
HttpStartup::run(__DIR__);
