<?php
declare(strict_types=1);

namespace LabLink\Reservations;

use PDO;

final class Queries
{
    public static function byRequestKey(PDO $db, int $actorId, string $key): ?array
    {
        $query = $db->prepare('SELECT r.reservation_id, r.reservation_no, r.starts_at, r.ends_at,
                r.purpose, i.asset_id
            FROM reservations r LEFT JOIN reservation_items i ON i.reservation_id = r.reservation_id
            WHERE r.user_id = ? AND r.request_key = ? ORDER BY i.asset_id');
        $query->execute([$actorId, $key]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return null;
        }
        $booking = $rows[0];
        $booking['asset_ids'] = array_map('intval', array_column($rows, 'asset_id'));
        return $booking;
    }

    /** An outstanding overdue loan blocks all slots. An active reservation blocks only overlapping slots. */
    public static function occupancyConflict(PDO $db, array $ids, string $start, string $end): ?array
    {
        $parameters = implode(',', array_fill(0, count($ids), '?'));
        $sql = self::occupancySql("i.asset_id IN ($parameters)", 'i.asset_id, (' . self::OVERDUE . ') AS overdue');
        $query = $db->prepare("$sql ORDER BY i.asset_id, overdue DESC LIMIT 1");
        $query->execute([...$ids, $end, $start]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row ? ['asset_id' => $row['asset_id'], 'reason' => $row['overdue'] ? 'OVERDUE_LOAN' : 'ASSET_CONFLICT'] : null;
    }

    public static function occupancyConflicts(PDO $db, array $ids, string $start, string $end): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $sql = self::occupancySql("i.asset_id IN ($marks)", 'i.asset_id, MAX(' . self::OVERDUE . ') AS overdue');
        $query = $db->prepare("$sql GROUP BY i.asset_id");
        $query->execute([...$ids, $end, $start]);
        $reasons = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $reasons[$row['asset_id']] = $row['overdue'] ? 'OVERDUE_LOAN' : 'ASSET_CONFLICT';
        }
        return $reasons;
    }

    private const OVERDUE = 'l.loan_id IS NOT NULL AND r.ends_at < CURRENT_TIMESTAMP';

    /** SQL fragments come from callers; the bound parameters end with end, then start. */
    public static function occupancySql(string $assetFilter, string $projection): string
    {
        return "SELECT $projection FROM reservation_items i
            JOIN reservations r ON r.reservation_id = i.reservation_id
            LEFT JOIN loans l ON l.reservation_item_id = i.item_id
            WHERE $assetFilter AND l.returned_at IS NULL
              AND ((" . self::OVERDUE . ")
                   OR (r.status IN ('CONFIRMED', 'IN_USE') AND r.starts_at < ? AND r.ends_at > ?))";
    }
}
