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
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $status = null,
        public readonly array $errors = [],
        public readonly ?string $hold = null,
        public readonly array $details = [],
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
