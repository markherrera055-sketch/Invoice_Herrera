<?php

namespace App\Services\Ops\Akaunting;

use RuntimeException;

/**
 * A failed Akaunting call or sync step.
 *
 *  - retryable: transient (network, timeout, 429, 5xx); the outbox retries with back-off.
 *  - hold: 'needs_review' (an operation the integration does not perform: refund,
 *    void, deletion, credit note, overpayment) or 'mismatch' (Akaunting accepted
 *    the data but its values differ from billing). Held records are not synced
 *    automatically again until someone retries them from the console.
 *  - otherwise permanent (configuration, credentials, validation): fails at once.
 *
 * Messages never contain credentials.
 */
class AkauntingException extends RuntimeException
{
    /** Nothing listens on the local tunnel end: the SSH tunnel is down (retried). */
    public const KIND_TUNNEL_UNAVAILABLE = 'tunnel_unavailable';

    /** Connected, but Akaunting gave no usable answer: down behind the tunnel, connection dropped, 502/503/504 (retried). */
    public const KIND_API_UNAVAILABLE = 'api_unavailable';

    /** Connect or response timeout (retried). */
    public const KIND_TIMEOUT = 'timeout';

    /** HTTP 401: API Key / API Token rejected (not retried). */
    public const KIND_AUTH_FAILED = 'auth_failed';

    /** HTTP 403: missing permission or company (not retried). */
    public const KIND_FORBIDDEN = 'forbidden';

    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $status = null,
        public readonly array $errors = [],
        public readonly ?string $hold = null,
        public readonly array $details = [],
        /** Transport / auth failures: one of the KIND_* constants (null for other errors). */
        public readonly ?string $kind = null,
    ) {
        parent::__construct($message);
    }

    public static function config(string $message): self
    {
        return new self('Akaunting configuration: ' . $message);
    }

    public static function data(string $message): self
    {
        return new self($message);
    }

    public static function review(string $message, array $details = []): self
    {
        return new self($message, false, null, [], 'needs_review', $details);
    }

    public static function mismatch(string $message, array $details): self
    {
        return new self($message, false, null, [], 'mismatch', $details);
    }

    public function isNotFound(): bool
    {
        // Akaunting answers lookups by number/email that match nothing with
        // HTTP 500 "No query results for model ..." (ApiController::errorInternal).
        return $this->status === 404
            || ($this->status === 500 && str_contains($this->getMessage(), 'No query results'));
    }

    public function hasFieldError(string $field): bool
    {
        return array_key_exists($field, $this->errors);
    }
}
