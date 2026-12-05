<?php

namespace App\Exceptions;

class TimingWarningException extends \RuntimeException
{
    public function __construct(string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
