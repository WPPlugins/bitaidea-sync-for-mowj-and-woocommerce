<?php

declare(strict_types=1);

namespace MowjWoo\Api;

use MowjWoo\Logging\Logger;

/**
 * HTTP transport for the Mowj API.
 *
 * Every response is JSON. Successful calls return the decoded body; anything
 * outside 2xx, and any transport failure, raises an ApiException carrying the
 * status, the API message and its validation errors.
 *
 * Only GET is retried by default: a POST that timed out may still have been
 * processed by Mowj, and repeating it could create a second invoice.
 */
final class Client
{
    private const RETRYABLE_STATUSES = [429, 500, 502, 503, 504];

    private const DEFAULT_GET_RETRIES = 2;

    private const MAX_BACKOFF_SECONDS = 30;

    public function __construct(
        private string $baseUrl,
        private ?string $token = null,
        private ?int $shopId = null,
        private int $timeout = 30
    ) {
    }

    /** Tenant bound to this client; authentication credentials remain private. */
    public function shopId(): ?int
    {
        return $this->shopId;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, [], $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function patch(string $path, array $body = []): array
    {
        return $this->request('PATCH', $path, [], $body);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function delete(string $path, array $query = []): array
    {
        return $this->request('DELETE', $path, $query);
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param array{retries?: int}      $options `retries` overrides the default retry count for this call.
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null, array $options = []): array
    {
        $method = strtoupper($method);
        $url = $this->url($path, $query);
        $retries = $options['retries'] ?? ($method === 'GET' ? self::DEFAULT_GET_RETRIES : 0);
        $maxAttempts = 1 + max(0, (int) $retries);

        for ($attempt = 1; ; $attempt++) {
            $startedAt = microtime(true);

            try {
                $response = $this->parse(wp_remote_request($url, $this->args($method, $body)), $method, $url);

                if ($response['status'] < 200 || $response['status'] > 299) {
                    throw new ApiException(
                        $response['message'],
                        $response['status'],
                        $response['errors'],
                        $response['body'],
                        $method,
                        $url,
                        $response['retry_after']
                    );
                }
            } catch (ApiException $exception) {
                $retryable = $exception->isNetworkError() || in_array($exception->status(), self::RETRYABLE_STATUSES, true);

                if (! $retryable || $attempt >= $maxAttempts) {
                    Logger::error('api', $exception->getMessage(), [
                        'method' => $method,
                        'path' => $path,
                        'status' => $exception->status(),
                        'attempts' => $attempt,
                        'errors' => $exception->errors(),
                    ]);

                    throw $exception;
                }

                $delay = $this->backoff($attempt, $exception->retryAfter());

                Logger::warning('api', 'Retrying a failed Mowj request.', [
                    'method' => $method,
                    'path' => $path,
                    'status' => $exception->status(),
                    'attempt' => $attempt,
                    'retry_in_seconds' => $delay,
                ]);

                usleep((int) round($delay * 1_000_000));

                continue;
            }

            Logger::debug('api', sprintf('%s %s responded %d.', $method, $path, $response['status']), [
                'method' => $method,
                'path' => $path,
                'status' => $response['status'],
                'attempt' => $attempt,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            return $response['body'];
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function url(string $path, array $query): string
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        $query = array_filter($query, static fn ($value) => $value !== null && $value !== '');

        // Encode raw values once. add_query_arg() expects pre-encoded values;
        // a literal # otherwise becomes a fragment and drops subsequent filters.
        if (str_contains($url, '#')) {
            throw new ApiException('API URLs must not contain fragments.');
        }

        return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?')
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function args(string $method, ?array $body): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'User-Agent' => sprintf('MowjWoo/%s (WordPress/%s)', MOWJ_WOO_VERSION, get_bloginfo('version')),
        ];

        if ($this->token !== null && $this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }

        if ($this->shopId !== null) {
            $headers['Shop-Id'] = (string) $this->shopId;
        }

        $args = [
            'method' => $method,
            'headers' => $headers,
            'timeout' => $this->timeout,
            // Never follow a redirect with the bearer token attached.
            'redirection' => 0,
            'sslverify' => true,
        ];

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $args['headers'] = $headers;
            $args['body'] = wp_json_encode($body);
        }

        return $args;
    }

    /**
     * @param array<string, mixed>|\WP_Error $response
     * @return array{status: int, body: array<string, mixed>, errors: array<string, mixed>, message: string, retry_after: ?int}
     */
    private function parse($response, string $method, string $url): array
    {
        if (is_wp_error($response)) {
            throw new ApiException($response->get_error_message(), 0, [], [], $method, $url); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, never output directly
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        $body = is_array($decoded) ? $decoded : [];

        $message = (string) ($body['message'] ?? '');
        if ($message === '') {
            $message = sprintf('Mowj returned HTTP %d.', $status);
        }

        return [
            'status' => $status,
            'body' => $body,
            'errors' => is_array($body['errors'] ?? null) ? $body['errors'] : [],
            'message' => $message,
            'retry_after' => $this->retryAfter($response),
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function retryAfter(array $response): ?int
    {
        $headers = wp_remote_retrieve_headers($response);
        $all = is_object($headers) && method_exists($headers, 'getAll') ? $headers->getAll() : (array) $headers;

        foreach ($all as $name => $value) {
            if (strcasecmp((string) $name, 'Retry-After') !== 0) {
                continue;
            }

            $seconds = is_array($value) ? (string) reset($value) : (string) $value;

            return ctype_digit(trim($seconds)) ? (int) trim($seconds) : null;
        }

        return null;
    }

    private function backoff(int $attempt, ?int $retryAfter): float
    {
        if ($retryAfter !== null && $retryAfter > 0) {
            return (float) min($retryAfter, self::MAX_BACKOFF_SECONDS);
        }

        $seconds = (2 ** ($attempt - 1)) + (random_int(0, 999) / 1000);

        return (float) min($seconds, self::MAX_BACKOFF_SECONDS);
    }
}
