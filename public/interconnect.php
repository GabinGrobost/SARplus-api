<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use CartoFLU\Interconnect\ApiHandler;

$handler = new ApiHandler();
$handler->handle();
