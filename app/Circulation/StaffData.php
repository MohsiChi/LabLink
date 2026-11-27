<?php
declare(strict_types=1);

namespace LabLink\Circulation;

use LabLink\Infrastructure\Database;

final class StaffData
{
    public function __construct(private readonly Database $db)
    {
    }

    public function models(): array
    {
        return $this->db->rows("SELECT model_id, CONCAT(brand, ' ', model_name) AS label
            FROM equipment_models ORDER BY model_name, model_id");
    }

    public function assets(string $tag, int $offset): array
    {
        $filter = $tag !== '' ? 'WHERE a.asset_tag = ?' : '';
        return $this->db->rows("SELECT a.asset_id, a.asset_tag, a.retired_at, a.asset_status, a.location_id,
                m.model_name, l.location_name
            FROM assets a JOIN equipment_models m USING (model_id) JOIN locations l USING (location_id)
            {$filter} ORDER BY a.asset_id DESC LIMIT 21 OFFSET {$offset}", $tag !== '' ? [$tag] : []);
    }

    public function assetByTag(string $tag): ?array
    {
        return $this->db->row('SELECT asset_id FROM assets WHERE asset_tag = ?', [$tag]);
    }

    public function tickets(string $tag, string $status, int $offset): array
    {
        $where = match ($status) {
            'OPEN' => 't.closed_at IS NULL',
            'CLOSED' => 't.closed_at IS NOT NULL',
            default => '1=1',
        };
        if ($tag !== '') {
            $where .= ' AND a.asset_tag = ?';
        }
        return $this->db->rows("SELECT t.ticket_id, a.asset_tag, t.opened_at, t.closed_at, t.close_outcome, t.reason
            FROM maintenance_tickets t JOIN assets a USING (asset_id) WHERE {$where}
            ORDER BY t.closed_at IS NOT NULL, t.opened_at DESC, t.ticket_id DESC LIMIT 21 OFFSET {$offset}",
            $tag === '' ? [] : [$tag]);
    }

    public function ticket(int $ticket): ?array
    {
        return $this->db->row("SELECT t.*, a.asset_tag, a.asset_status, u.account AS opened_account,
                closer.account AS closed_account
            FROM maintenance_tickets t JOIN assets a USING (asset_id) JOIN users u ON u.user_id = t.opened_by
            LEFT JOIN users closer ON closer.user_id = t.closed_by WHERE t.ticket_id = ?", [$ticket]);
    }

    public function affected(int $asset): array
    {
        return $this->db->rows("SELECT r.reservation_id, r.reservation_no, r.starts_at, r.ends_at, r.status
            FROM reservation_items i JOIN reservations r USING (reservation_id)
            LEFT JOIN loans l ON l.reservation_item_id = i.item_id
            WHERE i.asset_id = ? AND r.status IN ('CONFIRMED', 'IN_USE') AND r.ends_at > NOW()
                AND l.returned_at IS NULL ORDER BY r.starts_at LIMIT 20", [$asset]);
    }

    public function overview(): array
    {
        return $this->db->row("SELECT
            (SELECT COUNT(*) FROM reservations WHERE status = 'CONFIRMED' AND ends_at > NOW()) AS pickups,
            (SELECT COUNT(*) FROM loans l JOIN reservation_items i ON i.item_id = l.reservation_item_id
                JOIN reservations r USING (reservation_id) WHERE l.returned_at IS NULL AND r.ends_at < NOW()) AS overdue,
            (SELECT COUNT(*) FROM maintenance_tickets WHERE closed_at IS NULL) AS tickets");
    }

    public function checkoutTotals(string $from, string $to, int $category): array
    {
        $categorySql = $category ? ' AND m.category_id = ?' : '';
        return $this->db->rows("SELECT m.brand, m.model_name, COUNT(*) AS total
            FROM loans l JOIN reservation_items i ON i.item_id = l.reservation_item_id
            JOIN assets a USING (asset_id) JOIN equipment_models m USING (model_id)
            WHERE l.checked_out_at >= ? AND l.checked_out_at < DATE_ADD(?, INTERVAL 1 DAY) {$categorySql}
            GROUP BY m.model_id, m.brand, m.model_name ORDER BY total DESC, m.model_id LIMIT 20",
            $category ? [$from, $to, $category] : [$from, $to]);
    }

    public function overdue(int $category): array
    {
        $categorySql = $category ? ' AND m.category_id = ?' : '';
        return $this->db->rows("SELECT r.reservation_id, r.reservation_no, r.ends_at, a.asset_tag, u.account
            FROM loans l JOIN reservation_items i ON i.item_id = l.reservation_item_id
            JOIN reservations r USING (reservation_id) JOIN users u USING (user_id)
            JOIN assets a USING (asset_id) JOIN equipment_models m USING (model_id)
            WHERE l.returned_at IS NULL AND r.ends_at < NOW() {$categorySql}
            ORDER BY r.ends_at, l.loan_id LIMIT 20", $category ? [$category] : []);
    }

    public function backlog(int $category): array
    {
        $categorySql = $category ? ' AND m.category_id = ?' : '';
        return $this->db->rows("SELECT t.ticket_id, t.opened_at, t.reason, a.asset_tag
            FROM maintenance_tickets t JOIN assets a USING (asset_id) JOIN equipment_models m USING (model_id)
            WHERE t.closed_at IS NULL {$categorySql} ORDER BY t.opened_at, t.ticket_id LIMIT 20",
            $category ? [$category] : []);
    }
}
