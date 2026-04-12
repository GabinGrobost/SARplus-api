<?php

declare(strict_types=1);

http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
echo '{"ok":true,"service":"sarplus-api"}';
