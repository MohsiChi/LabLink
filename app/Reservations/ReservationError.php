<?php
declare(strict_types=1);

namespace LabLink\Reservations;

use RuntimeException;

final class ReservationError extends RuntimeException
{
    public function __construct(string $reason, int $status, public readonly ?int $assetId = null)
    {
        parent::__construct($reason, $status);
    }
}
