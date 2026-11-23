<?php

declare(strict_types=1);

namespace GraystackIT\Ship24\Exceptions;

use RuntimeException;
use Saloon\Exceptions\Request\RequestException;

/**
 * A Ship24 API call that failed.
 *
 * For an HTTP error the code is the status. The `errors` Ship24 answered with
 * travel along — each a `code` such as `tracker_not_updatable`,
 * `quota_limit_reached` or `parcel_not_found`, and a `message` — and on a
 * `429` so does the `Retry-After` header.
 */
class Ship24ApiException extends RuntimeException
{
    /**
     * @param  string  $message  The exception message.
     * @param  int  $code  The HTTP status, or 0 when the API was not reached.
     * @param  \Throwable|null  $previous  The underlying failure.
     * @param  array<int, array{code: string|null, message: string|null}>  $errors  Ship24's `errors` array.
     * @param  int|null  $retryAfter  Seconds until the rate limit resets (`Retry-After`).
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Build the exception for an HTTP error the API answered with.
     *
     * @param  RequestException  $e  The failed request.
     * @param  string  $message  The exception message.
     * @return self
     */
    public static function fromRequestException(RequestException $e, string $message): self
    {
        $response = $e->getResponse();
        $body     = json_decode($response->body(), true);
        $errors   = [];

        foreach ((is_array($body) && is_array($body['errors'] ?? null)) ? $body['errors'] : [] as $error) {
            if (! is_array($error)) {
                continue;
            }

            $errors[] = [
                'code'    => is_scalar($error['code'] ?? null) ? (string) $error['code'] : null,
                'message' => is_scalar($error['message'] ?? null) ? (string) $error['message'] : null,
            ];
        }

        $retryAfter = $response->header('Retry-After');
        $retryAfter = is_array($retryAfter) ? ($retryAfter[0] ?? null) : $retryAfter;

        return new self(
            $message,
            $response->status(),
            $e,
            errors: $errors,
            retryAfter: is_string($retryAfter) && is_numeric(trim($retryAfter)) ? (int) trim($retryAfter) : null,
        );
    }

    /**
     * The error codes Ship24 reported, in order.
     *
     * @return string[]
     */
    public function errorCodes(): array
    {
        return array_values(array_filter(array_column($this->errors, 'code'), 'is_string'));
    }

    /**
     * Whether Ship24 reported a given error code.
     *
     * @param  string  $code  An error code such as `tracker_not_updatable`.
     * @return bool
     */
    public function hasErrorCode(string $code): bool
    {
        return in_array($code, $this->errorCodes(), true);
    }

    /**
     * Whether the API refused the call because the rate limit was reached.
     *
     * @return bool
     */
    public function isRateLimited(): bool
    {
        return $this->getCode() === 429;
    }
}
