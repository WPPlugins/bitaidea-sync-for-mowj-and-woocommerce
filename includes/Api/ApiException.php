<?php

declare(strict_types=1);

namespace MowjWoo\Api;

use RuntimeException;

/**
 * A failed Mowj request. The status is 0 for transport failures (DNS, TLS,
 * timeout) so callers can tell "never reached the server" from an API answer.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $errors Validation errors returned by the API.
     * @param array<string, mixed> $body   Decoded response body, when there was one.
     */
    public function __construct(
        string $message,
        private int $status = 0,
        private array $errors = [],
        private array $body = [],
        private string $method = '',
        private string $url = '',
        private ?int $retryAfter = null
    ) {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return $this->body;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function url(): string
    {
        return $this->url;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function isNetworkError(): bool
    {
        return $this->status === 0;
    }

    public function isAuthError(): bool
    {
        return in_array($this->status, [401, 403], true);
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    public function isValidation(): bool
    {
        return $this->status === 422;
    }

    public function isServerError(): bool
    {
        return $this->status >= 500;
    }
}
