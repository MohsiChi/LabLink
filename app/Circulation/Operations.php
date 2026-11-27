<?php
declare(strict_types=1);

namespace LabLink\Circulation;

use LabLink\Http\RuleViolation;
use LabLink\Infrastructure\AssetLocks;
use LabLink\Infrastructure\Database;
use PDOException;
use Throwable;

final class Operations
{
    public function __construct(private readonly Database $db)
    {
    }

    public function cancel(int $id, int $student): void
    {
        $this->booking($id, $student, 'STUDENT', function (array $booking, array $items) use ($student): void {
            if ($booking['status'] === 'CANCELLED') {
                return;
            }
            if ($booking['status'] !== 'CONFIRMED' || array_filter(array_column($items, 'loan_id'))) {
                throw new RuleViolation('Only reservations awaiting pickup can be cancelled.', '仅可取消尚未领用的预约。', 409);
            }
            $this->db->run("UPDATE reservations SET status = 'CANCELLED' WHERE reservation_id = ?", [$booking['reservation_id']]);
            $this->event($booking['reservation_id'], $student, 'CANCELLED', 'Cancelled before pickup', $booking['now']);
        });
    }

    public function checkout(int $id, int $staff, string $verifiedAccount, array $tags): void
    {
        $this->booking($id, $staff, 'STAFF', function (array $booking, array $items, array $states) use ($staff, $verifiedAccount, $tags): void {
            $expected = array_column($items, 'asset_tag');
            sort($expected, SORT_STRING);
            sort($tags, SORT_STRING);
            if (!$expected || strcasecmp($booking['account'], $verifiedAccount) !== 0 || $expected !== $tags) {
                throw new RuleViolation('Verify the student account and every asset tag before checkout.',
                    '请核对学生账号及整单实物的标签。');
            }
            if (in_array($booking['status'], ['IN_USE', 'COMPLETED'], true)) {
                return;
            }
            if ($booking['status'] !== 'CONFIRMED' || $booking['now'] < $booking['starts_at']
                || $booking['now'] >= $booking['ends_at']) {
                throw new RuleViolation('Checkout is available during the confirmed reservation interval.',
                    '请在已确认预约的时段内办理领用。', 409);
            }
            foreach ($items as $item) {
                if (($states[$item['asset_id']] ?? null) !== 'Idle' || $item['loan_id'] !== null
                    || $this->unreturned($item['asset_id'])) {
                    throw new RuleViolation('A reserved unit is unavailable. No units were issued.',
                        '预约中有实物无法领用，整单领用未发生。', 409);
                }
            }
            foreach ($items as $item) {
                $this->db->run('INSERT INTO loans (reservation_item_id, checked_out_at, checkout_by) VALUES (?, ?, ?)',
                    [$item['item_id'], $booking['now'], $staff]);
            }
            $this->db->run("UPDATE reservations SET status = 'IN_USE' WHERE reservation_id = ?", [$booking['reservation_id']]);
            $this->event($booking['reservation_id'], $staff, 'CHECKED_OUT', 'All units issued', $booking['now']);
        });
    }

    public function returnUnit(int $id, int $loan, int $staff, string $condition, string $reason): void
    {
        $this->booking($id, $staff, 'STAFF', function (array $booking, array $items) use ($loan, $staff, $condition, $reason): void {
            $loans = array_column($items, null, 'loan_id');
            if (!$loan || !isset($loans[$loan])) {
                $this->missing();
            }
            $item = $loans[$loan];
            if ($item['returned_at'] !== null) {
                if ($condition === $item['return_condition'] && ($condition === 'OK' || $reason === $item['damage_reason'])) {
                    return;
                }
                throw new RuleViolation('A different return is already recorded.', '该实物已有不同的归还记录。', 409);
            }
            if ($booking['status'] !== 'IN_USE' || !in_array($condition, ['OK', 'DAMAGED'], true)) {
                throw new RuleViolation('Select a return condition for an issued unit.', '请选择已领用实物的归还状况。', 409);
            }
            $ticket = null;
            if ($condition === 'DAMAGED') {
                $ticket = $this->insertTicket($item['asset_id'], $staff, $reason, $booking['now']);
            }
            $this->db->run('UPDATE loans SET returned_at = ?, return_by = ?, return_condition = ?, damage_ticket_id = ?
                WHERE loan_id = ?', [$booking['now'], $staff, $condition, $ticket, $loan]);
            $this->event($booking['reservation_id'], $staff, 'RETURNED', 'Returned unit ' . $item['asset_tag'], $booking['now']);
            $outstanding = count(array_filter($items, static fn(array $unit): bool => $unit['returned_at'] === null));
            if ($outstanding === 1) {
                $this->db->run("UPDATE reservations SET status = 'COMPLETED' WHERE reservation_id = ?", [$booking['reservation_id']]);
                $this->event($booking['reservation_id'], $staff, 'COMPLETED', 'All units returned', $booking['now']);
            }
        });
    }

    public function openTicket(int $asset, int $staff, string $reason): int
    {
        return $this->asset($asset, $staff, function (string $state) use ($asset, $staff, $reason): int {
            if ($state === 'Retired') {
                throw new RuleViolation('This unit has been retired.', '该实物已退役。', 409);
            }
            $open = $this->db->row('SELECT ticket_id, opened_by, reason FROM maintenance_tickets WHERE open_asset_id = ?', [$asset]);
            if ($open && $open['opened_by'] === $staff && $open['reason'] === $reason) {
                return $open['ticket_id'];
            }
            if ($open) {
                throw new RuleViolation('This unit already has an open ticket.', '该实物已有未结工单。', 409);
            }
            $this->assertUnoccupied($asset);
            return $this->insertTicket($asset, $staff, $reason, $this->now());
        });
    }

    public function startRepair(int $ticket, int $staff): void
    {
        $this->ticket($ticket, $staff, function (array $work) : void {
            if ($work['closed_at'] !== null) {
                throw new RuleViolation('The ticket is already closed.', '该工单已结案。', 409);
            }
            $this->db->run("UPDATE assets SET asset_status = 'Maintenance'
                WHERE asset_id = ? AND asset_status = 'Broken'", [$work['asset_id']]);
        });
    }

    public function closeTicket(int $ticket, int $staff, string $outcome, string $resolution): void
    {
        $this->ticket($ticket, $staff, function (array $work) use ($ticket, $staff, $outcome, $resolution): void {
            if ($work['closed_at'] !== null) {
                if ($work['close_outcome'] === $outcome && $work['resolution'] === $resolution) {
                    return;
                }
                throw new RuleViolation('A different closure is already recorded.', '该工单已有不同的结案记录。', 409);
            }
            if (!in_array($outcome, ['RESTORED', 'RETIRED'], true)) {
                throw new RuleViolation('Select a repair outcome.', '请选择结案结果。');
            }
            if ($outcome === 'RETIRED') {
                $this->assertUnoccupied($work['asset_id']);
            }
            $this->db->run('UPDATE maintenance_tickets SET closed_at = CURRENT_TIMESTAMP,
                closed_by = ?, resolution = ?, close_outcome = ? WHERE ticket_id = ?', [$staff, $resolution, $outcome, $ticket]);
        });
    }

    public function move(int $asset, int $staff, int $location): void
    {
        $this->asset($asset, $staff, function (string $state) use ($asset, $location): void {
            if ($state === 'Retired' || $this->unreturned($asset)) {
                throw new RuleViolation('Recover the unit before moving it. Retired units cannot be moved.',
                    '请先收回实物。已退役实物不可调拨。', 409);
            }
            $this->db->run('UPDATE assets SET location_id = ? WHERE asset_id = ?', [$location, $asset]);
        });
    }

    public function retire(int $asset, int $staff): void
    {
        $this->asset($asset, $staff, function (string $state) use ($asset): void {
            if ($state === 'Retired') {
                return;
            }
            if ($this->db->row('SELECT ticket_id FROM maintenance_tickets WHERE open_asset_id = ?', [$asset])) {
                throw new RuleViolation('Close the open ticket before retirement.', '请先结案该实物的维修工单。', 409);
            }
            $this->assertUnoccupied($asset);
            $this->db->run('UPDATE assets SET retired_at = CURRENT_TIMESTAMP WHERE asset_id = ?', [$asset]);
        });
    }

    private function booking(int $id, int $actor, string $role, callable $work): void
    {
        $sql = 'SELECT r.*, u.account FROM reservations r JOIN users u USING (user_id) WHERE r.reservation_id = ?';
        $parameters = [$id];
        if ($role === 'STUDENT') {
            $sql .= ' AND r.user_id = ?';
            $parameters[] = $actor;
        }
        // Read immutable items before entering the transaction. Recheck the booking after locking its units.
        if (!$this->db->row($sql, $parameters)) {
            $this->missing();
        }
        $ids = array_column($this->db->rows('SELECT asset_id FROM reservation_items WHERE reservation_id = ?', [$id]), 'asset_id');
        $this->transaction(function () use ($ids, $sql, $parameters, $id, $actor, $role, $work): void {
            $states = AssetLocks::acquire($this->db, $ids);
            $head = $this->db->row('SELECT reservation_id FROM reservations WHERE reservation_id = ? FOR UPDATE', [$id]);
            $booking = $head ? $this->db->row($sql, $parameters) : null;
            if (!$booking) {
                $this->missing();
            }
            $this->verifyActor($actor, $role);
            $booking['now'] = $this->now();
            $items = $this->db->rows('SELECT i.item_id, i.asset_id, a.asset_tag,
                l.loan_id, l.returned_at, l.return_condition, t.reason AS damage_reason
                FROM reservation_items i JOIN assets a USING (asset_id)
                LEFT JOIN loans l ON l.reservation_item_id = i.item_id
                LEFT JOIN maintenance_tickets t ON t.ticket_id = l.damage_ticket_id
                WHERE i.reservation_id = ? ORDER BY i.asset_id', [$id]);
            $work($booking, $items, $states);
        });
    }

    private function ticket(int $ticket, int $staff, callable $work): void
    {
        $anchor = $this->db->row('SELECT asset_id FROM maintenance_tickets WHERE ticket_id = ?', [$ticket]);
        if (!$anchor) {
            $this->missing();
        }
        $this->asset($anchor['asset_id'], $staff, function () use ($ticket, $work): void {
            $row = $this->db->row('SELECT * FROM maintenance_tickets WHERE ticket_id = ? FOR UPDATE', [$ticket]);
            if (!$row) {
                $this->missing();
            }
            $work($row);
        });
    }

    private function asset(int $asset, int $staff, callable $work): mixed
    {
        return $this->transaction(function () use ($asset, $staff, $work): mixed {
            $states = AssetLocks::acquire($this->db, [$asset]);
            if (!isset($states[$asset])) {
                $this->missing();
            }
            $this->verifyActor($staff, 'STAFF');
            return $work($states[$asset]);
        });
    }

    private function transaction(callable $work): mixed
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($error instanceof PDOException && in_array((int) ($error->errorInfo[1] ?? 0), [1205, 1213], true)) {
                throw new RuleViolation('The unit is busy. Try the operation again.', '该实物正由其他操作处理，请重试。', 503);
            }
            throw $error;
        }
    }

    private function verifyActor(int $actor, string $role): void
    {
        if (!$this->db->row("SELECT user_id FROM users WHERE user_id = ? AND role = ? AND account_status = 'ACTIVE'
            LOCK IN SHARE MODE", [$actor, $role])) {
            throw new RuleViolation('Your account cannot perform this action.', '当前账号无权执行该操作。', 403);
        }
    }

    private function unreturned(int $asset): bool
    {
        return (bool) $this->db->row('SELECT l.loan_id FROM reservation_items i
            JOIN loans l ON l.reservation_item_id = i.item_id WHERE i.asset_id = ? AND l.returned_at IS NULL LIMIT 1', [$asset]);
    }

    private function assertUnoccupied(int $asset): void
    {
        if ($this->unreturned($asset) || $this->db->row("SELECT i.item_id FROM reservation_items i
            JOIN reservations r USING (reservation_id) WHERE i.asset_id = ?
            AND r.status IN ('CONFIRMED', 'IN_USE') AND r.ends_at > CURRENT_TIMESTAMP LIMIT 1", [$asset])) {
            throw new RuleViolation('An open loan or active reservation still references this unit.',
                '该实物仍有未归还借出或有效预约。', 409);
        }
    }

    private function insertTicket(int $asset, int $staff, string $reason, string $time): int
    {
        if ($this->db->row('SELECT ticket_id FROM maintenance_tickets WHERE open_asset_id = ?', [$asset])) {
            throw new RuleViolation('This unit already has an open ticket.', '该实物已有未结工单。', 409);
        }
        $this->db->run('INSERT INTO maintenance_tickets (asset_id, opened_by, reason, opened_at) VALUES (?, ?, ?, ?)',
            [$asset, $staff, $reason, $time]);
        return (int) $this->db->lastInsertId();
    }

    private function now(): string
    {
        return $this->db->row('SELECT CURRENT_TIMESTAMP AS now')['now'];
    }

    private function event(int $id, int $actor, string $type, string $note, string $time): void
    {
        $this->db->run('INSERT INTO reservation_events (reservation_id, actor_id, event_type, note, occurred_at)
            VALUES (?, ?, ?, ?, ?)', [$id, $actor, $type, $note, $time]);
    }

    private function missing(): never
    {
        throw new RuleViolation('The requested record was not found.', '未找到该记录。', 404);
    }
}
