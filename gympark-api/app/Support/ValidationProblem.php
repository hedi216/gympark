<?php

namespace App\Support;

use RuntimeException;

/** 400 body identical in shape to the ASP.NET Core ValidationProblemDetails. */
class ValidationProblem extends RuntimeException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct('One or more validation errors occurred.');
    }
}
