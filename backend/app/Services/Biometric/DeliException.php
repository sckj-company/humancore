<?php

namespace App\Services\Biometric;

use RuntimeException;

class DeliException extends RuntimeException
{
    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly array $arguments = [],
        ?string $message = null,
    ) {
        $formatted = $message ?? trim($errorCode.' '.($arguments !== [] ? json_encode($arguments) : ''));

        parent::__construct($formatted);
    }
}
