<?php
declare(strict_types=1);

namespace LabLink\Reservations;

use LabLink\Infrastructure\AssetLocks;
use LogicException;
use PDO;
use PDOException;
use Throwable;

require_once __DIR__ . '/../Infrastructure/AssetLocks.php';
require_once __DIR__ . '/ReservationRequest.php';
require_once __DIR__ . '/Queries.php';

final class Reservations
{
    public function __construct(private readonly PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $db->exec("SET SESSION time_zone = '+08:00'");
    }

    /** The caller supplies the authenticated student's ID. This method owns the transaction. */
    public function reserve(
        int $actorId,
        array $assetIds,
        string $start,
        string $end,
        string $purpose,
        string $requestKey,
    ): array {
        if ($this->db->inTransaction()) {
            throw new LogicException('reserve() owns its transaction and cannot join another one.');
        }
        $request = new ReservationRequest($actorId, $assetIds, $start, $end, $purpose, $requestKey);
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->commitReservation($request);
            } catch (PDOException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                if ($driverCode === 1062) {
                    $existing = Queries::byRequestKey($this->db, $actorId, $requestKey);
                    if ($existing !== null) {
                        return $request->replay($existing);
                    }
                }
                if (!in_array($driverCode, [1205, 1213], true)) {
                    throw $e;
                }
                if ($attempt >= 1) {
                    throw new ReservationError('DATABASE_BUSY', 503);
                }
            }
        }
    }

    private function commitReservation(ReservationRequest $request): array
    {
        $db = $this->db;
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $existing = Queries::byRequestKey($db, $request->actorId, $request->requestKey);
            if ($existing === null) {
                $states = AssetLocks::acquire($db, $request->assetIds);
                $existing = Queries::byRequestKey($db, $request->actorId, $request->requestKey);
            }
            $student = $db->prepare("SELECT user_id FROM users
                WHERE user_id = ? AND role = 'STUDENT' AND account_status = 'ACTIVE' LOCK IN SHARE MODE");
            $student->execute([$request->actorId]);
            if ($student->fetchColumn() === false) {
                throw new ReservationError('STUDENT_REQUIRED', 403);
            }
            if ($existing !== null) {
                $result = $request->replay($existing);
            } else {
                $this->checkAvailability($request, $states);
                $result = $this->insertReservation($request);
            }
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function checkAvailability(ReservationRequest $request, array $states): void
    {
        $clock = $this->db->prepare("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:00') AS earliest,
            DATE_ADD(NOW(), INTERVAL 30 DAY) AS latest, TIMESTAMPDIFF(SECOND, ?, ?) AS duration_seconds");
        $clock->execute([$request->startsAt, $request->endsAt]);
        $bounds = $clock->fetch(PDO::FETCH_ASSOC);
        $seconds = (int) $bounds['duration_seconds'];
        if ($seconds <= 0 || $seconds > 72 * 3600
            || $request->startsAt < $bounds['earliest'] || $request->startsAt > $bounds['latest']) {
            throw new ReservationError('INVALID_TIME', 422);
        }
        foreach ($request->assetIds as $id) {
            match ($states[$id] ?? null) {
                'Idle', 'Borrowed' => null,
                'Broken' => throw new ReservationError('ASSET_BROKEN', 409, $id),
                'Maintenance' => throw new ReservationError('ASSET_MAINTENANCE', 409, $id),
                'Retired' => throw new ReservationError('ASSET_RETIRED', 409, $id),
                default => throw new ReservationError('ASSET_NOT_FOUND', 404, $id),
            };
        }
        $conflict = Queries::occupancyConflict($this->db, $request->assetIds, $request->startsAt, $request->endsAt);
        if ($conflict !== null) {
            throw new ReservationError($conflict['reason'], 409, (int) $conflict['asset_id']);
        }
    }

    private function insertReservation(ReservationRequest $request): array
    {
        $number = 'LL-' . strtoupper(bin2hex(random_bytes(10)));
        $insert = $this->db->prepare('INSERT INTO reservations
            (reservation_no, user_id, starts_at, ends_at, request_key, purpose) VALUES (?, ?, ?, ?, ?, ?)');
        $insert->execute([$number, $request->actorId, $request->startsAt, $request->endsAt,
            $request->requestKey, $request->purpose]);
        $id = (int) $this->db->lastInsertId();
        $item = $this->db->prepare('INSERT INTO reservation_items (reservation_id, asset_id) VALUES (?, ?)');
        foreach ($request->assetIds as $assetId) {
            $item->execute([$id, $assetId]);
        }
        $event = $this->db->prepare("INSERT INTO reservation_events (reservation_id, actor_id, event_type, note)
            VALUES (?, ?, 'CREATED', 'Reservation confirmed')");
        $event->execute([$id, $request->actorId]);
        return ['reservation_id' => $id, 'reservation_no' => $number, 'replayed' => false];
    }
}
