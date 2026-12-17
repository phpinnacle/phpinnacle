<?php

namespace PHPinnacle\Cerber\Exceptions\Api;

use Illuminate\Auth\AuthenticationException;
use PHPinnacle\Cerber\Exceptions\ApiException;

final class UnauthenticatedException extends ApiException
{
    public function __construct(string $message = 'Unauthenticated.', ?\Throwable $previous = null)
    {
        parent::__construct('unauthenticated', $message, 401, null, $previous);
    }

    public static function from(AuthenticationException $e): self
    {
        return new self(previous: $e);
    }
}
