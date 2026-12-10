<?php
declare(strict_types=1);

namespace AvivaRide\Core;

use RuntimeException;

final class AppException extends RuntimeException
{
    private string $errorCode;
    private int $statusCode;
    private array $details;

    public function __construct(
        string $errorCode,
        string $message,
        int $statusCode = 400,
        array $details = []
    ) {
        parent::__construct($message, $statusCode);
        $this->errorCode = $errorCode;
        $this->statusCode = $statusCode;
        $this->details = $details;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getDetails(): array
    {
        return $this->details;
    }
}
