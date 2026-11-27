<?php
declare(strict_types=1);

namespace LabLink\Catalog;

use DateTimeImmutable;
use LabLink\Http\RuleViolation;
use LabLink\Infrastructure\Database;
use LabLink\Reservations\Queries;
use LabLink\Reservations\ReservationRequest;
use PDOException;

final class Catalog
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function interval(string $start, string $end): array
    {
        $start = ReservationRequest::localTime($start)->format('Y-m-d H:i:s');
        $end = ReservationRequest::localTime($end)->format('Y-m-d H:i:s');
        if ($end <= $start || strtotime($end) - strtotime($start) > 72 * 3600) {
            throw new RuleViolation('Select an interval longer than zero and at most 72 hours.',
                '请选择大于零且不超过 72 小时的时段。');
        }
        return [$start, $end];
    }

    public static function defaultSlot(): array
    {
        $now = new DateTimeImmutable();
        return [$now->format('Y-m-d\TH:i'), $now->modify('+1 hour')->format('Y-m-d\TH:i')];
    }

    public function categories(): array
    {
        return $this->db->rows('SELECT category_id, category_name FROM categories ORDER BY category_name');
    }

    public function locations(): array
    {
        return $this->db->rows('SELECT location_id, location_name FROM locations ORDER BY location_name');
    }

    public function models(string $text, int $category, int $location, ?array $slot, int $offset): array
    {
        $where = ['a.retired_at IS NULL'];
        $params = [];
        if ($location) {
            $where[] = 'a.location_id = ?';
            $params[] = $location;
        }
        if ($slot) {
            $where[] = "a.asset_status IN ('Idle','Borrowed')
                AND NOT EXISTS (SELECT 1 FROM maintenance_tickets t WHERE t.open_asset_id = a.asset_id)
                AND NOT EXISTS (" . Queries::occupancySql('i.asset_id = a.asset_id', '1') . ')';
            array_push($params, $slot[1], $slot[0]);
        }
        $filters = [implode(' AND ', $where)];
        if ($category) {
            $filters[] = 'm.category_id = ?';
            $params[] = $category;
        }
        if ($text !== '') {
            $filters[] = "(m.model_name LIKE ? ESCAPE '!' OR m.brand LIKE ? ESCAPE '!' OR a.asset_tag = ?)";
            $like = '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            array_push($params, $like, $like, $text);
        }

        return $this->db->rows('SELECT m.model_id, m.brand, m.model_name, c.category_name,
                COUNT(*) AS units
            FROM equipment_models m JOIN categories c USING (category_id)
            JOIN assets a USING (model_id) WHERE ' . implode(' AND ', $filters) . "
            GROUP BY m.model_id, m.brand, m.model_name, c.category_name
            ORDER BY m.model_name, m.model_id LIMIT 21 OFFSET {$offset}", $params);
    }

    public function model(int $id): ?array
    {
        return $this->db->row('SELECT m.*, c.category_name FROM equipment_models m
            JOIN categories c USING (category_id) WHERE m.model_id = ?', [$id]);
    }

    public function units(int $model, int $location, ?array $slot, int $offset): array
    {
        $rows = $this->db->rows("SELECT a.asset_id, a.asset_tag, a.asset_status, a.retired_at, l.location_name,
                t.ticket_id AS open_ticket_id
            FROM assets a JOIN locations l USING (location_id)
            LEFT JOIN maintenance_tickets t ON t.open_asset_id = a.asset_id
            WHERE a.model_id = ? " . ($location ? ' AND a.location_id = ?' : '') . "
            ORDER BY a.retired_at IS NOT NULL, a.asset_tag LIMIT 21 OFFSET {$offset}",
            $location ? [$model, $location] : [$model]);
        if (!$rows || !$slot) {
            return $rows;
        }
        $reasons = Queries::occupancyConflicts($this->db, array_column($rows, 'asset_id'), ...$slot);
        foreach ($rows as &$row) {
            $row['availability'] = match (true) {
                $row['retired_at'] !== null => 'Retired',
                $row['asset_status'] === 'Broken' => 'Broken',
                $row['asset_status'] === 'Maintenance' || $row['open_ticket_id'] !== null => 'Maintenance',
                default => $reasons[$row['asset_id']] ?? 'AVAILABLE',
            };
        }
        return $rows;
    }

    public function selectedUnits(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        return $this->db->rows("SELECT a.asset_id, a.asset_tag, a.model_id, a.retired_at, m.model_name, l.location_name
            FROM assets a JOIN equipment_models m USING (model_id) JOIN locations l USING (location_id)
            WHERE a.asset_id IN ($marks) ORDER BY a.asset_tag", $ids);
    }

    public function saved(int $user, int $offset): array
    {
        return $this->db->rows("SELECT m.model_id, m.brand, m.model_name, f.created_at
            FROM favorites f JOIN equipment_models m USING (model_id) WHERE f.user_id = ?
            ORDER BY f.created_at DESC, m.model_id DESC LIMIT 21 OFFSET {$offset}", [$user]);
    }

    public function favorite(int $user, int $model, bool $save): void
    {
        if ($save) {
            try {
                $this->db->run('INSERT INTO favorites (user_id, model_id) VALUES (?, ?)', [$user, $model]);
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                    throw $error;
                }
            }
        } else {
            $this->db->run('DELETE FROM favorites WHERE user_id = ? AND model_id = ?', [$user, $model]);
        }
    }
}
