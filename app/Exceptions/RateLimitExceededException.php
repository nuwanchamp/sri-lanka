<?php

namespace App\Exceptions;

use Illuminate\Http\Exceptions\ThrottleRequestsException;

class RateLimitExceededException extends ThrottleRequestsException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $problemType,
        public readonly string $detail,
        array $headers,
    ) {
        parent::__construct($detail, null, $headers);
    }
}
