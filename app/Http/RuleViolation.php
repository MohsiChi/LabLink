<?php
declare(strict_types=1);

namespace LabLink\Http;

use RuntimeException;

final class RuleViolation extends RuntimeException
{
    public function __construct(string $message, public readonly string $chinese, int $status = 422)
    {
        parent::__construct($message, $status);
    }
}
