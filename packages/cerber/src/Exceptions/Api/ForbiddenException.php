<?php

namespace PHPinnacle\Cerber\Exceptions\Api;

use PHPinnacle\Cerber\Exceptions\ApiException;

final class ForbiddenException extends ApiException
{
    public function __construct(string $message = 'Access denied.', string $code = 'forbidden')
    {
        parent::__construct($code, $message, 403);
    }
}
