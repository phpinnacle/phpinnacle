<?php

namespace PHPinnacle\Cerber\Exceptions\Api;

use PHPinnacle\Cerber\Exceptions\ApiException;

final class NotFoundException extends ApiException
{
    public function __construct(string $message = 'Resource not found.')
    {
        parent::__construct('not_found', $message, 404);
    }
}
