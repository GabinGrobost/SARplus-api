<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use SARplus\Interconnect\ApiHandler;

$handler = new ApiHandler();
$handler->handle();
