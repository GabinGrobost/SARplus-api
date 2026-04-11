<?php

declare(strict_types=1);

namespace SARplus\Interconnect;

use RuntimeException;

final class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        public readonly string $codeName,
        string $message
    ) {
        parent::__construct($message);
    }
}
