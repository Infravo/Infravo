<?php

namespace App\Exceptions;

use RuntimeException;

class SapException extends RuntimeException
{
    public function isClientError(): bool
    {
        return $this->getCode() >= 400 && $this->getCode() < 500 && ! in_array($this->getCode(), [408, 429], true);
    }
}
