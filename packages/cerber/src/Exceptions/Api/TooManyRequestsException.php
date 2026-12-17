<?php

namespace PHPinnacle\Cerber\Exceptions\Api;

use PHPinnacle\Cerber\Exceptions\ApiException;

final class TooManyRequestsException extends ApiException
{
    public function __construct(string $message = 'Too many requests.')
    {
        parent::__construct('too_many_requests', $message, 429);
    }
}
