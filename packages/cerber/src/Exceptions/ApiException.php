<?php

namespace PHPinnacle\Cerber\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class ApiException extends CerberException
{
    /** @param array<string, list<string>>|null $errors */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status = 400,
        private readonly ?array $errors = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /** @return array<string, list<string>>|null */
    public function getErrors(): ?array
    {
        return $this->errors;
    }

    public function render(Request $request): JsonResponse
    {
        return $this->toResponse();
    }

    public function toResponse(): JsonResponse
    {
        $payload = [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ];

        if ($this->errors !== null) {
            $payload['errors'] = $this->errors;
        }

        return response()->json($payload, $this->status);
    }
}
