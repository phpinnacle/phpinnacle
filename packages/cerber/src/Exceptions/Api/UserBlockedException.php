<?php

namespace PHPinnacle\Cerber\Exceptions\Api;

use PHPinnacle\Cerber\Exceptions\ApiException;

final class UserBlockedException extends ApiException
{
    public function __construct(string $message = 'User is blocked or archived.')
    {
        parent::__construct('user_blocked', $message, 403);
    }
}
