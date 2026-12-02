<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class ResourceGoneException extends HttpException
{
    /**
     * Create a new class instance.
     */
    public function __construct(?string $message = null)
    {
        parent::__construct(410, $message ?? 'The requested resource no longer exists.');
    }
}
