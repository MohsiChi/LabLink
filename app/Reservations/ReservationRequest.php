<?php
declare(strict_types=1);

namespace LabLink\Reservations;

use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__ . '/ReservationError.php';

/** Canonical values shared by the availability checks, INSERT and replay comparison. */
final readonly class ReservationRequest
{
    public array $assetIds;
    public string $startsAt;
    public string $endsAt;
    public string $purpose;

    public function __construct(
        public int $actorId,
        array $assetIds,
        string $start,
        string $end,
        string $purpose,
        public string $requestKey,
    ) {
        if (count($assetIds) < 1 || count($assetIds) > 3) {
            throw new ReservationError('INVALID_ASSETS', 422);
        }
        $unique = [];
        foreach ($assetIds as $raw) {
            if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
                throw new ReservationError('INVALID_ASSETS', 422);
            }
            $id = (int) $raw;
            if ($id < 1 || $id > 4294967295 || isset($unique[$id])) {
                throw new ReservationError('INVALID_ASSETS', 422);
            }
            $unique[$id] = true;
        }
        ksort($unique, SORT_NUMERIC);
        $this->assetIds = array_keys($unique);

        $from = self::localTime($start);
        $until = self::localTime($end);
        $this->startsAt = $from->format('Y-m-d H:i:s');
        $this->endsAt = $until->format('Y-m-d H:i:s');
        $this->purpose = trim($purpose);
        if ($this->purpose === '' || !mb_check_encoding($this->purpose, 'UTF-8')
            || mb_strlen($this->purpose, 'UTF-8') > 255) {
            throw new ReservationError('INVALID_PURPOSE', 422);
        }
        if (!preg_match('/\A[\x20-\x7E]{1,80}\z/', $requestKey) || trim($requestKey) !== $requestKey) {
            throw new ReservationError('INVALID_REQUEST_KEY', 422);
        }
    }

    public static function localTime(string $input): DateTimeImmutable
    {
        $value = str_replace('T', ' ', $input);
        if (strlen($value) === 16) {
            $value .= ':00';
        }
        if (!preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value)) {
            throw new ReservationError('INVALID_TIME', 422);
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('Asia/Hong_Kong'));
        if (!$time || $time->format('Y-m-d H:i:s') !== $value || $value < '1000-01-01') {
            throw new ReservationError('INVALID_TIME', 422);
        }
        return $time;
    }

    public function replay(array $booking): array
    {
        if ($booking['starts_at'] !== $this->startsAt || $booking['ends_at'] !== $this->endsAt
            || $booking['purpose'] !== $this->purpose || $booking['asset_ids'] !== $this->assetIds) {
            throw new ReservationError('IDEMPOTENCY_MISMATCH', 409);
        }
        return [
            'reservation_id' => (int) $booking['reservation_id'],
            'reservation_no' => $booking['reservation_no'],
            'replayed' => true,
        ];
    }
}
