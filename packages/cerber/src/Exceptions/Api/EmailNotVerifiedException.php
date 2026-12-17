<?php

namespace PHPinnacle\Cerber\Exceptions\Api;

use PHPinnacle\Cerber\Exceptions\ApiException;

final class EmailNotVerifiedException extends ApiException
{
    public function __construct(string $message = 'Email is not verified.')
    {
        parent::__construct('email_not_verified', $message, 403);
    }
}
