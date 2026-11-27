<?php
declare(strict_types=1);

namespace LabLink\Reservations;

use LabLink\Infrastructure\Database;

final class Bookings
{
    public const STATUSES = ['CONFIRMED', 'IN_USE', 'COMPLETED', 'CANCELLED'];

    public function __construct(private readonly Database $db)
    {
    }

    public function list(?int $user, string $status, string $query, ?string $day, string $tag, int $offset,
        string $number = '', string $account = ''): array
    {
        $clauses = ['1=1'];
        $params = [];
        if ($user !== null) {
            $clauses[] = 'r.user_id = ?';
            $params[] = $user;
        }
        if (in_array($status, self::STATUSES, true)) {
            $clauses[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($query !== '') {
            $clauses[] = '(r.reservation_no = ? OR u.account = ?)';
            array_push($params, $query, $query);
        }
        if ($day !== null) {
            $clauses[] = 'r.starts_at < DATE_ADD(?, INTERVAL 1 DAY) AND r.ends_at > ?';
            array_push($params, $day, $day);
        }
        if ($tag !== '') {
            $clauses[] = 'EXISTS (SELECT 1 FROM reservation_items i JOIN assets a USING (asset_id)
                WHERE i.reservation_id = r.reservation_id AND a.asset_tag = ?)';
            $params[] = $tag;
        }
        if ($number !== '') {
            $clauses[] = 'r.reservation_no = ?';
            $params[] = $number;
        }
        if ($account !== '') {
            $clauses[] = 'u.account = ?';
            $params[] = $account;
        }
        return $this->db->rows('SELECT r.reservation_id, r.reservation_no, r.status, r.starts_at, r.ends_at, u.account
            FROM reservations r JOIN users u USING (user_id) WHERE ' . implode(' AND ', $clauses) . "
            ORDER BY r.starts_at DESC, r.reservation_id DESC LIMIT 21 OFFSET {$offset}", $params);
    }

    public function find(int $id, ?int $user): ?array
    {
        $sql = 'SELECT r.*, u.account, CURRENT_TIMESTAMP AS now
            FROM reservations r JOIN users u USING (user_id) WHERE r.reservation_id = ?';
        return $user === null
            ? $this->db->row($sql, [$id])
            : $this->db->row($sql . ' AND r.user_id = ?', [$id, $user]);
    }

    public function items(int $id): array
    {
        return $this->db->rows("SELECT i.item_id, a.asset_id, a.asset_tag, m.model_name, l.location_name,
                loan.loan_id, loan.checked_out_at, loan.returned_at, loan.return_condition, loan.damage_ticket_id,
                CASE WHEN a.retired_at IS NOT NULL THEN 'Retired' ELSE a.asset_status END AS asset_status
            FROM reservation_items i JOIN assets a USING (asset_id)
            JOIN locations l USING (location_id) JOIN equipment_models m USING (model_id)
            LEFT JOIN loans loan ON loan.reservation_item_id = i.item_id
            WHERE i.reservation_id = ? ORDER BY a.asset_tag", [$id]);
    }

    public function events(int $id): array
    {
        return $this->db->rows('SELECT e.event_type, e.occurred_at, u.account
            FROM reservation_events e JOIN users u ON u.user_id = e.actor_id
            WHERE e.reservation_id = ? ORDER BY e.occurred_at, e.event_id', [$id]);
    }

    public function loans(int $user, int $offset): array
    {
        return $this->db->rows("SELECT l.loan_id, l.checked_out_at, l.returned_at, l.return_condition,
                l.returned_at IS NULL AND r.ends_at < CURRENT_TIMESTAMP AS overdue,
                r.ends_at, r.reservation_id, r.reservation_no, a.asset_tag
            FROM reservations r JOIN reservation_items i USING (reservation_id)
            JOIN loans l ON l.reservation_item_id = i.item_id JOIN assets a USING (asset_id)
            WHERE r.user_id = ?
            ORDER BY l.returned_at IS NOT NULL, l.checked_out_at DESC, l.loan_id DESC
            LIMIT 21 OFFSET {$offset}", [$user]);
    }
}
