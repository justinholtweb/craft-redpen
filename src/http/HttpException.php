<?php

namespace justinholtweb\redpen\http;

use RuntimeException;

/**
 * A network backend could not be reached, or answered with something unusable.
 */
class HttpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $responseBody = null,
    ) {
        parent::__construct($message, $statusCode);
    }
}
