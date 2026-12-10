<?php

namespace App\Support;

use RuntimeException;

class ApiException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}
