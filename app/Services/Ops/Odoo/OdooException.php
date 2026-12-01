<?php

namespace App\Services\Ops\Odoo;

use RuntimeException;

class OdooException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $faultCode = null,
    ) {
        parent::__construct($message);
    }
}
