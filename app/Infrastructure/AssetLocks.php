<?php
declare(strict_types=1);

namespace LabLink\Infrastructure;

use LogicException;
use PDO;

final class AssetLocks
{
    /** Acquire each physical asset by primary key, always in ascending order. */
    public static function acquire(PDO $db, array $ids): array
    {
        if (!$db->inTransaction()) {
            throw new LogicException('Asset locks require an active transaction.');
        }
        sort($ids, SORT_NUMERIC);
        $lock = $db->prepare("SELECT CASE
                WHEN a.retired_at IS NOT NULL THEN 'Retired'
                WHEN a.asset_status = 'Broken' THEN 'Broken'
                WHEN t.ticket_id IS NOT NULL THEN 'Maintenance'
                ELSE a.asset_status END
            FROM assets a LEFT JOIN maintenance_tickets t ON t.open_asset_id = a.asset_id
            WHERE a.asset_id = ? FOR UPDATE");
        $states = [];
        foreach ($ids as $id) {
            $lock->execute([$id]);
            $state = $lock->fetchColumn();
            if ($state !== false) {
                $states[$id] = $state;
            }
        }
        return $states;
    }
}
